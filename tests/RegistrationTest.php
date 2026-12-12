<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegistrationTest extends WebTestCase
{
    private const PASSWORD = '1234567890';

    private string $email;
    private string $username;

    protected function setUp(): void
    {
        parent::setUp();

        $this->username = 'member_'.bin2hex(random_bytes(8));
        $this->email = $this->username.'@example.com';
    }

    public function testMemberCanRegisterSignInAndSignOut(): void
    {
        $client = self::createClient();
        $anonymousSession = $this->submitRegistration($client, self::PASSWORD);

        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(1);

        $user = $this->findRegisteredUser();
        self::assertInstanceOf(User::class, $user);
        self::assertSame($this->username, $user->username);
        self::assertEqualsCanonicalizing(['ROLE_STUDENT', 'ROLE_USER'], $user->getRoles());
        self::assertFalse($user->emailVerified);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertNotSame(self::PASSWORD, $user->getPassword());
        self::assertTrue($hasher->isPasswordValid($user, self::PASSWORD));

        $user->emailTwoFactorEnabled = false;
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signIn($client);
        self::assertNotNull($anonymousSession);
        $authenticatedSession = $client->getCookieJar()->get($anonymousSession->getName());
        self::assertNotNull($authenticatedSession);
        self::assertNotSame($anonymousSession->getValue(), $authenticatedSession->getValue());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-email', 'Unverified');
        $verificationUrl = $this->registrationVerificationLink();

        $client->request('GET', $verificationUrl);
        self::assertResponseRedirects('/account', 303);
        self::assertEmailCount(1);
        self::assertSame($authenticatedSession->getValue(), $client->getCookieJar()->get($anonymousSession->getName())?->getValue());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-username', $this->username);
        self::assertSelectorTextContains('#profile-email', 'Verified');
        $client->submitForm('Logout', serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $client->request('GET', '/login');
        $client->submitForm('Sign in', [
            '_username' => $this->email,
            '_password' => self::PASSWORD,
            '_remember_me' => true,
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertEmailCount(1);

        $rememberMe = $client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($rememberMe);
        self::assertEqualsWithDelta(time() + 604800, $rememberMe->getExpiresTime(), 5);

        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-username', $this->username);

        $client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);

        $client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/logout', ['_csrf_token' => 'invalid'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        $client->submitForm('Logout', serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseRedirects('/');
        self::assertResponseHasCookie('REMEMBERME');
        self::assertNull($client->getCookieJar()->get('REMEMBERME'));

        $client->request('GET', '/account');
        self::assertResponseRedirects('/login');
    }

    public function testMismatchedPasswordsDoNotCreateAnAccount(): void
    {
        $this->submitRegistration(self::createClient(), self::PASSWORD.'-different');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'The password fields must match.');
        self::assertNull($this->findRegisteredUser());
    }

    public function testUnverifiedStudentCanSignInWithoutAnEmailCode(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(1);

        $this->signIn($client);
        self::assertEmailCount(1);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-email', 'Unverified');

        $crawler = $client->request('GET', '/account/edit');
        self::assertSelectorTextContains('#email-two-factor-status', 'Disabled');
        self::assertSelectorExists('#email-two-factor-action:disabled');
        $client->request('POST', '/account/email-two-factor', [
            'email_two_factor_preference_dto' => [
                'enabled' => '1',
                '_token' => $crawler->filter('input[name="email_two_factor_preference_dto[_token]"]')->attr('value'),
            ],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[aria-labelledby="email-two-factor-heading"]', 'Verify your email before enabling 2FA.');
        self::assertFalse($this->findRegisteredUser()->isEmailAuthEnabled());
    }

    public function testStudentCanCorrectAnUnverifiedAddressWithTheirPassword(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseRedirects('/login', 303);
        $oldLink = $this->registrationVerificationLink();
        $this->signIn($client);

        $client->request('GET', '/account');
        $client->clickLink('Account settings');
        $correctedAddress = 'corrected-'.$this->email;
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $otherUser = new User();
        $otherUser->username = $this->username.'_other';
        $otherUser->email = 'taken-'.$this->email;
        $otherUser->password = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($otherUser, self::PASSWORD);
        $entityManager->persist($otherUser);
        $entityManager->flush();

        $client->submitForm('Update email address', [
            'account_email_dto[email]' => $otherUser->email,
            'account_email_dto[currentPassword]' => 'incorrect-password',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#account_email_dto_email_error1', 'This email is already in use.');
        self::assertEmailCount(1);

        $client->submitForm('Update email address', [
            'account_email_dto[email]' => $correctedAddress,
            'account_email_dto[currentPassword]' => 'incorrect-password',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(1);
        self::assertNotNull($this->findRegisteredUser());

        $client->submitForm('Update email address', [
            'account_email_dto[email]' => $correctedAddress,
            'account_email_dto[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(2);
        $replacement = self::getMailerMessage(1);
        self::assertInstanceOf(TemplatedEmail::class, $replacement);
        self::assertSame($correctedAddress, $replacement->getTo()[0]->getAddress());
        $newLink = $this->verificationLinkFromEmail($replacement);

        $client->request('GET', $oldLink);
        self::assertResponseStatusCodeSame(400);
        $this->email = $correctedAddress;
        $this->signIn($client);
        $client->request('GET', '/account');
        self::assertSelectorTextContains('#profile-email', 'Unverified');

        $client->request('GET', $newLink);
        self::assertResponseRedirects('/account', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('#profile-email', 'Verified');
    }

    public function testVerificationAndEmailTwoFactorChallenge(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseRedirects('/login', 303);

        $url = $this->registrationVerificationLink();

        [$path, $query] = explode('?', $url, 2);
        parse_str($query, $parameters);
        self::assertEqualsWithDelta(time() + 3600, (int) $parameters['expires'], 10);
        unset($parameters['_hash'], $parameters['_expiration']);
        $parameters['expires'] = time() - 1;
        $expiredUrl = self::getContainer()->get(UriSigner::class)->sign(
            $path.'?'.http_build_query($parameters),
            $parameters['expires'],
        );
        $client->request('GET', $expiredUrl);
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', $url.'&tampered=1');
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($this->findRegisteredUser()->emailVerified);

        $otherUser = new User();
        $otherUser->username = $this->username.'_other';
        $otherUser->email = 'other-'.$this->email;
        $otherUser->password = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($otherUser, self::PASSWORD);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($otherUser);
        $entityManager->flush();
        $client->restart();
        $client->loginUser($otherUser);
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->findRegisteredUser()->emailVerified);

        $client->restart();
        $client->request('GET', $url);
        self::assertResponseRedirects('/login', 303);
        self::assertTrue($this->findRegisteredUser()->emailVerified);
        $client->request('GET', '/account');
        self::assertResponseRedirects('/login');

        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(400);

        $this->signIn($client);
        self::assertResponseRedirects();
        $client->request('GET', $url);
        self::assertResponseRedirects('/2fa');
        $client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');

        $client->request('GET', '/2fa');
        self::assertResponseIsSuccessful();
        $code = $this->findRegisteredUser()->getEmailAuthCode();
        self::assertNotNull($code);
        $wrongCode = $code === '000000' ? '111111' : '000000';

        $client->request('POST', '/2fa_check', ['_auth_code' => $code]);
        self::assertResponseRedirects('/2fa');
        $client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');

        $this->submitTwoFactorCode($client, $wrongCode);
        self::assertResponseRedirects('/2fa');
        $this->submitTwoFactorCode($client, $code);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertNull($this->findRegisteredUser()->authCode);
    }

    public function testEmailTwoFactorRejectsSupersededExpiredAndMalformedCodes(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        $client->request('GET', $this->registrationVerificationLink());
        self::assertResponseRedirects('/login', 303);

        $this->signIn($client);
        $client->request('GET', '/2fa');
        $user = $this->findRegisteredUser();
        self::assertInstanceOf(User::class, $user);
        $newCode = $user->getEmailAuthCode();
        self::assertNotNull($newCode);

        $replacement = $newCode === '100000' ? '100001' : '100000';
        $user->setEmailAuthCode($replacement);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->submitTwoFactorCode($client, $newCode);
        self::assertResponseRedirects('/2fa');

        $previousClock = Clock::get();
        $clock = new MockClock($previousClock->now());
        $clock->sleep(300);
        Clock::set($clock);
        try {
            $this->submitTwoFactorCode($client, $replacement);
            self::assertResponseRedirects('/2fa');
        } finally {
            Clock::set($previousClock);
        }

        // A legacy code without expiry must not be accepted even when the digits match.
        $this->findRegisteredUser()->authCode = $replacement;
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->submitTwoFactorCode($client, $replacement);
        self::assertResponseRedirects('/login');

        $client->request('GET', '/account');
        self::assertResponseRedirects('/login');
    }

    public function testVerifiedMemberCanDisableEmailTwoFactorFromAccountSettings(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        $user = $this->findRegisteredUser();
        self::assertInstanceOf(User::class, $user);
        $user->emailVerified = true;
        $user->emailTwoFactorEnabled = true;
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        self::assertSelectorTextContains('#email-two-factor-status', 'Enabled');
        self::assertSelectorExists('#email-two-factor-dialog input[type="password"]');
        foreach (['', 'incorrect-password'] as $password) {
            $client->submitForm('Confirm disable', [
                'email_two_factor_preference_dto[currentPassword]' => $password,
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('#email-two-factor-dialog[data-reopen]');
            self::assertTrue($this->findRegisteredUser()->emailTwoFactorEnabled);
        }

        $client->submitForm('Confirm disable', [
            'email_two_factor_preference_dto[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/login', 303);
        self::assertFalse($this->findRegisteredUser()->emailTwoFactorEnabled);
    }

    public function testVerificationResendRequiresCsrfAndRespectsCooldown(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertEmailCount(1);
        self::assertResponseRedirects('/login', 303);

        $this->signIn($client);
        $client->request('POST', '/verify-email/resend');
        self::assertResponseStatusCodeSame(403);
        self::assertEmailCount(1);

        $client->request('GET', '/account/edit');
        $client->submitForm('Verify email');
        self::assertResponseRedirects('/account/edit', 303);
        $client->followRedirect();
        $client->submitForm('Verify email');
        self::assertResponseRedirects('/account/edit', 303);
        self::assertEmailCount(2);
        $client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Please wait a minute');
    }

    public function testDuplicateRegistrationLeavesTheExistingAccountIntact(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseRedirects('/login', 303);
        $user = $this->findRegisteredUser();
        self::assertInstanceOf(User::class, $user);
        $originalId = $user->id;
        $originalHash = $user->getPassword();

        $this->submitRegistration($client, self::PASSWORD, username: $this->username.'_different');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'This email is already in use.');
        self::assertEmailCount(1);

        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'This username is already in use.');
        $user = $this->findRegisteredUser();
        self::assertInstanceOf(User::class, $user);
        self::assertSame($originalId, $user->id);
        self::assertSame($originalHash, $user->getPassword());
    }

    public function testVerifiedMemberCanSignInWithoutOptingIntoEmailCodes(): void
    {
        $client = self::createClient();
        $this->submitRegistration($client, self::PASSWORD);
        self::assertResponseRedirects('/login', 303);
        $url = $this->registrationVerificationLink();
        $user = $this->findRegisteredUser();
        $user->emailTwoFactorEnabled = false;
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('GET', $url);
        self::assertResponseRedirects('/login', 303);

        $this->signIn($client);
        self::assertEmailCount(1);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    private function registrationVerificationLink(): string
    {
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame($this->email, $email->getTo()[0]->getAddress());

        return $this->verificationLinkFromEmail($email);
    }

    private function verificationLinkFromEmail(TemplatedEmail $email): string
    {
        $link = (new Crawler($email->getHtmlBody()))->filter('a')->attr('href');
        self::assertNotNull($link);

        return $link;
    }

    private function submitRegistration(KernelBrowser $client, string $confirmation, ?string $username = null): ?Cookie
    {
        $client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="user_registration_dto[emailTwoFactorEnabled]"]');
        $session = $client->getCookieJar()->get($client->getRequest()->getSession()->getName());

        $client->submitForm('Create account', [
            'user_registration_dto[username]' => $username ?? $this->username,
            'user_registration_dto[email]' => $this->email,
            'user_registration_dto[plainPassword][first]' => self::PASSWORD,
            'user_registration_dto[plainPassword][second]' => $confirmation,
        ]);

        return $session;
    }

    private function signIn(KernelBrowser $client, bool $rememberMe = false): void
    {
        $client->request('GET', '/login');
        $client->submitForm('Sign in', [
            '_username' => $this->email,
            '_password' => self::PASSWORD,
            '_remember_me' => $rememberMe,
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function submitTwoFactorCode(KernelBrowser $client, string $code): void
    {
        $form = $client->request('GET', '/2fa')->filter('form[action="/2fa_check"]')->form();
        $client->submit($form, ['_auth_code' => $code]);
    }

    private function findRegisteredUser(): ?User
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager->getRepository(User::class)->findOneBy(['email' => $this->email]);
    }
}
