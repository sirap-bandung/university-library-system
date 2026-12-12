<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class AuthenticationTest extends WebTestCase
{
    private const string PASSWORD = 'original-password';
    private const string NEW_PASSWORD = '1234567890';

    public function testPasswordResetIsSingleUseAndNewPasswordCanSignIn(): void
    {
        $client = self::createClient();
        $user = $this->createUser(emailTwoFactorEnabled: true);
        $email = $user->email;

        $this->requestReset($client, $email);
        self::assertEmailCount(1);
        $resetEmail = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $resetEmail);
        $resetUrl = $this->linkFromEmail($resetEmail);
        $knownConfirmation = $client->followRedirect()->filter('p')->first()->text();

        $this->requestReset($client, $email);
        self::assertEmailCount(1);
        $this->requestReset($client, 'missing-'.$email);
        self::assertEmailCount(1);
        self::assertSame($knownConfirmation, $client->followRedirect()->filter('p')->first()->text());

        $client->request('GET', $resetUrl);
        self::assertResponseRedirects('/reset-password/reset');
        $client->followRedirect();
        $this->submitNewPassword($client, '123456789');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Your password should be at least 10 characters.');

        $this->submitNewPassword($client, self::NEW_PASSWORD);
        self::assertResponseRedirects('/');

        $client->request('GET', $resetUrl);
        $client->followRedirect();
        self::assertResponseRedirects('/reset-password/');

        $this->signIn($client, $email, self::NEW_PASSWORD);
        self::assertResponseRedirects();
        $client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');
        $client->followRedirect();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $updatedUser = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $updatedUser);
        $code = $updatedUser->getEmailAuthCode();
        self::assertNotNull($code);
        $form = $client->getCrawler()->filter('form[action="/2fa_check"]')->form();
        $client->submit($form, ['_auth_code' => $code]);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
    }

    public function testExpiredResetTokenCannotOpenResetForm(): void
    {
        $client = self::createClient();
        $user = $this->createUser();
        $this->requestReset($client, $user->email);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        $resetUrl = $this->linkFromEmail($email);

        self::getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()
            ->update(ResetPasswordRequest::class, 'r')
            ->set('r.expiresAt', ':expired')
            ->where('r.user = :user')
            ->setParameter('expired', new \DateTimeImmutable('-1 second'))
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();

        $client->request('GET', $resetUrl);
        $client->followRedirect();
        self::assertResponseRedirects('/reset-password/');
    }

    public function testLoginIsThrottledAfterThreeFailures(): void
    {
        $client = self::createClient();
        $email = $this->createUser()->email;

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->signIn($client, $email, 'incorrect-password');
            self::assertResponseRedirects('/login');
        }

        $this->signIn($client, $email, self::PASSWORD);
        self::assertResponseRedirects('/login');
        self::assertEmailCount(0);
        $client->followRedirect();
        self::assertSelectorTextContains('form', 'Too many failed login attempts');
    }

    public function testStaffCannotOpenTheAdminDashboard(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_STAFF']), 'main');
        $client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminCanOpenTheAdminDashboard(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_ADMIN']), 'main');
        $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    #[TestWith([User::ROLE_STAFF, 200])]
    #[TestWith([User::ROLE_STUDENT, 403])]
    #[TestWith([User::ROLE_LECTURER, 403])]
    #[TestWith([User::ROLE_ADMIN, 200])]
    public function testOnlyStaffAndAdminsCanOpenManageUsers(string $role, int $status): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser([$role]), 'main');
        $client->request('GET', '/admin/users');

        self::assertResponseStatusCodeSame($status);
        if ($status === 200) {
            self::assertSelectorExists('a[href="/admin/users"]');
        }
    }

    public function testAnonymousVisitorCannotOpenManageUsers(): void
    {
        $client = self::createClient();
        $client->request('GET', '/admin/users');

        self::assertResponseRedirects('/login');
    }

    #[TestWith([User::ROLE_STUDENT])]
    #[TestWith([User::ROLE_LECTURER])]
    public function testSignedInMemberCanReturnHomeFromLoginAndDeniedPage(string $role): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser([$role]));
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="_password"]');
        self::assertSelectorExists('a[href="/"]');

        $client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextSame('h1', 'Access denied');
        $client->clickLink('Go to the main page');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a.menu-item[href^="/admin"]');

        $client->xmlHttpRequest('GET', '/admin/users', ['_dt' => 'dt', 'draw' => 1]);
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testAdminCanSignOutFromTheSidebar(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser([User::ROLE_ADMIN]), 'main');
        $client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();

        $client->submitForm('Logout', serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects('/');

        $client->request('GET', '/admin/users');
        self::assertResponseRedirects('/login');
    }

    public function testStaffWithPendingTwoFactorCannotOpenManageUsers(): void
    {
        $client = self::createClient();
        $target = $this->createUser([User::ROLE_STUDENT]);
        $staff = $this->createUser([User::ROLE_STAFF], emailTwoFactorEnabled: true);
        $this->signIn($client, $staff->email, self::PASSWORD);
        self::assertResponseRedirects();

        foreach (['/admin/users', '/admin/users?_dt=dt&draw=1', '/admin/users/'.$target->id] as $url) {
            $client->request('GET', $url);
            self::assertResponseRedirects('/2fa');
        }
    }

    #[TestWith([User::ROLE_STAFF])]
    #[TestWith([User::ROLE_ADMIN])]
    public function testRememberedUserMustSignInAgainForManageUsers(string $role): void
    {
        $client = self::createClient();
        $target = $this->createUser([User::ROLE_STUDENT]);
        $actor = $this->createUser([$role]);
        $client->request('GET', '/login');
        $client->submitForm('Sign in', [
            '_username' => $actor->email,
            '_password' => self::PASSWORD,
            '_remember_me' => true,
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects('/');
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);

        self::ensureKernelShutdown();
        $rememberedClient = self::createClient();
        $rememberedClient->getCookieJar()->set($cookie);
        $rememberedClient->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(RememberMeToken::class, self::getContainer()->get(TokenStorageInterface::class)->getToken());

        foreach (['/admin/users', '/admin/users?_dt=dt&draw=1', '/admin/users/'.$target->id] as $url) {
            $rememberedClient->request('GET', $url);
            self::assertResponseRedirects('/login');
        }
    }

    public function testMemberCanViewAndUpdateTheirOwnUsername(): void
    {
        $client = self::createClient();
        $member = $this->createUser();
        $otherMember = $this->createUser();
        $email = $member->email;
        $otherUsername = $otherMember->username;
        $newUsername = $member->username.'_edited';
        $client->loginUser($member, 'main');

        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-username', $member->username);
        self::assertSelectorTextContains('#profile-email', $email);
        self::assertSelectorTextContains('#profile-email .badge', 'Verified');
        $client->clickLink('Account settings');
        $client->submitForm('Save username', ['account_details_dto[username]' => ' '.$newUsername.' ']);

        self::assertResponseRedirects('/account/edit', 303);
        $client->request('GET', '/account');
        self::assertSelectorTextContains('#profile-username', $newUsername);
        $users = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class);
        self::assertSame($newUsername, $users->find($member->id)->username);
        self::assertSame($otherUsername, $users->find($otherMember->id)->username);
    }

    public function testDuplicateUsernameIsRejectedAndCurrentUsernameCanBeKept(): void
    {
        $client = self::createClient();
        $member = $this->createUser();
        $otherMember = $this->createUser();
        $client->loginUser($member, 'main');
        $client->request('GET', '/account/edit');
        $client->submitForm('Save username', ['account_details_dto[username]' => $otherMember->username]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[aria-labelledby="username-heading"] form', 'This username is already in use.');
        $client->submitForm('Save username', ['account_details_dto[username]' => $member->username]);
        self::assertResponseRedirects('/account/edit', 303);
    }

    public function testSignedOutVisitorCannotViewOrEditAccount(): void
    {
        $client = self::createClient();
        $client->request('GET', '/account');
        self::assertResponseRedirects('/login');
        $client->request('GET', '/account/edit');
        self::assertResponseRedirects('/login');
        $client->request('POST', '/account/edit');
        self::assertResponseRedirects('/login');
    }

    public function testEmailChangeRequiresConfirmationAndConsumesLink(): void
    {
        $client = self::createClient();
        $member = $this->createUser();
        $other = $this->createUser();
        $oldEmail = $member->email;
        $newEmail = 'new-'.$oldEmail;
        $client->loginUser($member);
        $client->request('GET', '/account/edit');
        $client->submitForm('Send verification link', [
            'account_email_dto[email]' => $other->email,
            'account_email_dto[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);

        $client->submitForm('Send verification link', [
            'account_email_dto[email]' => $newEmail,
            'account_email_dto[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/account/edit', 303);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame($newEmail, $email->getTo()[0]->getAddress());
        $link = $this->linkFromEmail($email);
        $client->request('GET', '/account');
        self::assertSelectorTextContains('#profile-email', $oldEmail);

        $client->loginUser($other);
        $client->request('GET', $link);
        self::assertResponseStatusCodeSame(400);
        $client->loginUser($member);
        $client->request('POST', $link);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $link);
        $client->submitForm('Confirm new email');
        self::assertResponseRedirects('/login', 303);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $updated = $entityManager->find(User::class, $member->id);
        self::assertSame($newEmail, $updated->email);
        self::assertTrue($updated->emailVerified);
        $client->loginUser($updated);
        $client->request('GET', $link);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAccountPasswordChangeChecksCurrentPasswordAndSignsOut(): void
    {
        $client = self::createClient();
        $member = $this->createUser(emailTwoFactorEnabled: true);
        $client->loginUser($member);
        $client->request('GET', '/account/edit');
        $fields = [
            'account_password_dto[currentPassword]' => 'wrong-password',
            'account_password_dto[plainPassword][first]' => self::NEW_PASSWORD,
            'account_password_dto[plainPassword][second]' => self::NEW_PASSWORD,
        ];
        $client->submitForm('Change password', $fields);
        self::assertResponseStatusCodeSame(422);

        $fields['account_password_dto[currentPassword]'] = self::PASSWORD;
        $fields['account_password_dto[plainPassword][second]'] = 'different-password';
        $client->submitForm('Change password', $fields);
        self::assertResponseStatusCodeSame(422);

        $fields['account_password_dto[plainPassword][first]'] = '123456789';
        $fields['account_password_dto[plainPassword][second]'] = '123456789';
        $client->submitForm('Change password', $fields);
        self::assertResponseStatusCodeSame(422);

        $fields['account_password_dto[plainPassword][first]'] = self::NEW_PASSWORD;
        $fields['account_password_dto[plainPassword][second]'] = self::NEW_PASSWORD;
        $client->submitForm('Change password', $fields);
        self::assertResponseRedirects('/login', 303);
        $client->request('GET', '/account');
        self::assertResponseRedirects('/login');

        $this->signIn($client, $member->email, self::PASSWORD);
        self::assertResponseRedirects('/login');
        $this->signIn($client, $member->email, self::NEW_PASSWORD);
        self::assertResponseRedirects();
        $client->request('GET', '/account');
        self::assertResponseRedirects('/2fa');
    }

    public function testEmailChangeCooldownReplacementAndExpiry(): void
    {
        $client = self::createClient();
        $member = $this->createUser();
        $client->loginUser($member);
        $fields = [
            'account_email_dto[email]' => 'first-'.$member->email,
            'account_email_dto[currentPassword]' => self::PASSWORD,
        ];
        $client->request('GET', '/account/edit');
        $client->submitForm('Send verification link', $fields);
        self::assertResponseRedirects('/account/edit', 303);
        $firstMail = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $firstMail);
        $firstLink = $this->linkFromEmail($firstMail);

        $fields['account_email_dto[email]'] = 'second-'.$member->email;
        $client->request('GET', '/account/edit');
        $client->submitForm('Send verification link', $fields);
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(1);

        self::getContainer()->get('limiter.account_email_change')->create((string) $member->id)->reset();
        $client->submitForm('Send verification link', $fields);
        self::assertResponseRedirects('/account/edit', 303);
        self::assertEmailCount(2);
        $secondMail = self::getMailerMessage(1);
        self::assertInstanceOf(TemplatedEmail::class, $secondMail);
        $secondLink = $this->linkFromEmail($secondMail);
        $client->request('GET', $firstLink);
        self::assertResponseStatusCodeSame(400);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $updated = $entityManager->find(User::class, $member->id);
        $updated->pendingEmailExpiresAt = new \DateTimeImmutable('-1 second');
        $entityManager->flush();
        $client->request('GET', $secondLink);
        self::assertResponseStatusCodeSame(400);
    }

    #[TestWith(['ROLE_STUDENT'])]
    #[TestWith(['ROLE_LECTURER'])]
    #[TestWith(['ROLE_STAFF'])]
    #[TestWith(['ROLE_ADMIN'])]
    public function testUnverifiedAccountCanSignInWithoutEmailCode(string $role): void
    {
        $client = self::createClient();
        $user = $this->createUser([$role], emailVerified: false);
        $this->signIn($client, $user->email, self::PASSWORD);
        self::assertResponseRedirects('/');
        self::assertEmailCount(0);

        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#profile-email', 'Unverified');

        $client->request('GET', '/admin');
        self::assertResponseStatusCodeSame($role === User::ROLE_ADMIN ? 200 : 403);

        $this->requestReset($client, $user->email);
        self::assertEmailCount(0);
    }

    public function testUnverifiedAdminCanUpdateTheirOwnEmail(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_ADMIN'], emailVerified: false);
        $newEmail = 'updated-'.$user->email;
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $client->submitForm('Update email address', [
            'account_email_dto[email]' => $newEmail,
            'account_email_dto[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame($newEmail, $email->getTo()[0]->getAddress());

        $updatedUser = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->id);
        self::assertInstanceOf(User::class, $updatedUser);
        self::assertSame($newEmail, $updatedUser->email);
        self::assertFalse($updatedUser->emailVerified);
        self::assertContains('ROLE_ADMIN', $updatedUser->getRoles());
    }

    private function linkFromEmail(TemplatedEmail $email): string
    {
        $link = (new Crawler($email->getHtmlBody()))->filter('a')->attr('href');
        self::assertNotNull($link);

        return $link;
    }

    /** @param list<string> $roles */
    private function createUser(array $roles = [], bool $emailVerified = true, bool $emailTwoFactorEnabled = false): User
    {
        $user = new User();
        $user->username = 'auth_'.bin2hex(random_bytes(8));
        $user->email = $user->username.'@example.test';
        $user->emailVerified = $emailVerified;
        $user->emailTwoFactorEnabled = $emailTwoFactorEnabled;
        $user->roles = $roles;
        $user->libraryCard = null;
        $user->password = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function requestReset(KernelBrowser $client, string $email): void
    {
        $form = $client->request('GET', '/reset-password/')->filter('form')->form();
        $client->submit($form, ['reset_password_request_dto[email]' => $email], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects('/reset-password/check-email');
    }

    private function submitNewPassword(KernelBrowser $client, string $password): void
    {
        $form = $client->getCrawler()->filter('form')->form();
        $client->submit($form, [
            'change_password_dto[plainPassword][first]' => $password,
            'change_password_dto[plainPassword][second]' => $password,
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function signIn(KernelBrowser $client, string $email, string $password): void
    {
        $client->request('GET', '/login');
        $client->submitForm('Sign in', [
            '_username' => $email,
            '_password' => $password,
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }
}
