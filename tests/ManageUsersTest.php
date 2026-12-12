<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use App\Tests\Support\UserManagementCases;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ManageUsersTest extends WebTestCase
{
    private const int USERNAME_COLUMN = 1;
    private const int ROLES_COLUMN = 4;

    private KernelBrowser $client;
    private string $prefix;

    /** @var array<string, User> */
    private array $targets = [];

    #[\Override]
    protected function setUp(): void
    {
        // Debug error pages are very large, and these tests request many denied URLs.
        $this->client = self::createClient(['debug' => false]);
        // Other tests leave accounts behind, so a unique prefix identifies the rows created here.
        $this->prefix = 'manage'.bin2hex(random_bytes(6));
        foreach (UserManagementCases::targets() as $name => [$roles, $deleted]) {
            $this->targets[$name] = $this->persistUser($this->prefix, $roles, $deleted);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        // PHPUnit keeps every test object, so release the browser and fixtures.
        unset($this->client);
        $this->targets = [];
        parent::tearDown();
    }

    public function testStaffCallbackReturnsOnlyPermittedRowsAndCounts(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $result = $this->table(['search' => ['value' => $this->prefix]]);

        $expected = $this->usernames(static fn (array $case): bool => $case[2]);
        self::assertEqualsCanonicalizing($expected, array_column($result['data'], 'username'));
        self::assertSame(count($expected), $result['recordsFiltered']);
        // The unfiltered total must not reveal how many accounts Staff cannot see.
        self::assertSame($this->countStaffVisibleUsers(), $result['recordsTotal']);
        self::assertLessThan($this->countAllUsers(), $result['recordsTotal']);
    }

    public function testStaffInitialCallbackAndUnlimitedLengthStayScoped(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $visible = $this->countStaffVisibleUsers();

        $initial = $this->table(['_init' => 'true']);
        self::assertSame($visible, $initial['recordsTotal']);
        self::assertSame($visible, $initial['recordsFiltered']);

        $all = $this->table(['length' => -1]);
        self::assertCount($visible, $all['data']);
        foreach ($this->usernames(static fn (array $case): bool => !$case[2]) as $excluded) {
            self::assertNotContains($excluded, array_column($all['data'], 'username'));
        }
    }

    public function testStaffSearchCannotFindExcludedUsers(): void
    {
        $this->signInAs([User::ROLE_STAFF]);

        foreach (UserManagementCases::targets() as $name => [, , $visible]) {
            foreach ([$this->targets[$name]->username, $this->targets[$name]->email] as $term) {
                $result = $this->table(['search' => ['value' => $term]]);
                self::assertSame($visible ? 1 : 0, $result['recordsFiltered'], $name);
                self::assertCount($visible ? 1 : 0, $result['data'], $name);
            }
        }
    }

    public function testStaffSortingStaysScoped(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $expected = $this->usernames(static fn (array $case): bool => $case[2]);
        sort($expected);

        foreach (['asc' => $expected, 'desc' => array_reverse($expected)] as $direction => $order) {
            $result = $this->table([
                'search' => ['value' => $this->prefix],
                'order' => [['column' => self::USERNAME_COLUMN, 'dir' => $direction]],
            ]);
            self::assertSame($order, array_column($result['data'], 'username'));
        }
    }

    public function testStaffPaginationCountsOnlyPermittedRows(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $expected = $this->usernames(static fn (array $case): bool => $case[2]);
        $seen = [];

        for ($start = 0; $start < count($expected); $start += 2) {
            $page = $this->table([
                'search' => ['value' => $this->prefix],
                'order' => [['column' => 0, 'dir' => 'asc']],
                'start' => $start,
                'length' => 2,
            ]);
            self::assertSame(count($expected), $page['recordsFiltered']);
            self::assertCount(min(2, count($expected) - $start), $page['data']);
            array_push($seen, ...array_column($page['data'], 'username'));
        }

        self::assertEqualsCanonicalizing($expected, $seen);
    }

    public function testTamperedColumnSearchCannotWidenTheStaffScope(): void
    {
        $this->signInAs([User::ROLE_STAFF]);

        $excluded = $this->table($this->columnSearch([self::USERNAME_COLUMN => $this->targets['student and admin']->username]));
        self::assertSame([], $excluded['data']);
        self::assertSame(0, $excluded['recordsFiltered']);

        // The roles column is not searchable, so a forged search on it must leave the scope unchanged.
        $forged = $this->table($this->columnSearch([self::USERNAME_COLUMN => $this->prefix, self::ROLES_COLUMN => User::ROLE_ADMIN]));
        self::assertEqualsCanonicalizing(
            $this->usernames(static fn (array $case): bool => $case[2]),
            array_column($forged['data'], 'username'),
        );
    }

    public function testStaffFiltersStayInsideTheStaffScope(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $visible = $this->countStaffVisibleUsers();

        foreach ([User::ROLE_STUDENT, User::ROLE_LECTURER, User::ROLE_STAFF] as $role) {
            $result = $this->table(['role' => $role, 'search' => ['value' => $this->prefix]]);
            self::assertEqualsCanonicalizing(
                $this->usernames(static fn (array $case): bool => $case[2] && in_array($role, $case[0], true)),
                array_column($result['data'], 'username'),
            );
        }

        $result = $this->table(['role' => User::ROLE_ADMIN]);
        self::assertSame([], $result['data']);
        self::assertSame(0, $result['recordsFiltered']);
        self::assertSame($visible, $result['recordsTotal']);
    }

    public function testAdminFiltersMatchExactRolesAndStatus(): void
    {
        $this->signInAs([User::ROLE_ADMIN]);
        $similar = $this->persistUser($this->prefix, ['ROLE_STUDENT_ASSISTANT']);

        foreach ([User::ROLE_STUDENT, User::ROLE_LECTURER, User::ROLE_STAFF, User::ROLE_ADMIN] as $role) {
            foreach (['active' => false, 'deleted' => true] as $status => $deleted) {
                $result = $this->table(['role' => $role, 'status' => $status, 'search' => ['value' => $this->prefix]]);
                $expected = $this->usernames(static fn (array $case): bool => $case[1] === $deleted && in_array($role, $case[0], true));
                self::assertEqualsCanonicalizing($expected, array_column($result['data'], 'username'), "$role $status");
                self::assertSame(count($expected), $result['recordsFiltered']);
                self::assertNotContains($similar->username, array_column($result['data'], 'username'));
            }
        }
    }

    /** @param array<string, mixed> $query */
    #[TestWith([['role' => 'ROLE_UNKNOWN']])]
    #[TestWith([['role' => '%']])]
    #[TestWith([['role' => 'role_student']])]
    #[TestWith([['role' => ['ROLE_STUDENT']]])]
    #[TestWith([['status' => 'missing']])]
    public function testUnknownFilterValuesAreRejected(array $query): void
    {
        $this->signInAs([User::ROLE_ADMIN]);
        $this->client->request('GET', '/admin/users', ['_dt' => 'dt', 'draw' => 1, ...$query]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testFilterFormOffersOnlyWhatTheActorCanSee(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $crawler = $this->client->request('GET', '/admin/users');
        self::assertSame(['', 'ROLE_STUDENT', 'ROLE_LECTURER', 'ROLE_STAFF'], $crawler->filter('#filter-role option')->extract(['value']));
        self::assertSelectorExists('#filter-status');
        $this->client->submitForm('Filter', ['role' => User::ROLE_LECTURER], 'GET');
        self::assertSelectorExists('#filter-role option[value="ROLE_LECTURER"][selected]');

        $this->signInAs([User::ROLE_ADMIN]);
        $crawler = $this->client->request('GET', '/admin/users');
        self::assertCount(5, $crawler->filter('#filter-role option'));
        self::assertSelectorExists('#filter-status');
    }

    /** @param list<string> $roles */
    #[TestWith([[User::ROLE_ADMIN]])]
    #[TestWith([[User::ROLE_STAFF, User::ROLE_ADMIN]])]
    public function testAdminCallbackStillReturnsEveryUser(array $roles): void
    {
        $this->signInAs($roles);
        $result = $this->table(['search' => ['value' => $this->prefix]]);

        self::assertEqualsCanonicalizing(
            $this->usernames(static fn (): bool => true),
            array_column($result['data'], 'username'),
        );
        self::assertSame($this->countAllUsers(), $result['recordsTotal']);
    }

    #[TestWith([User::ROLE_STUDENT])]
    #[TestWith([User::ROLE_LECTURER])]
    public function testMembersCannotCallTheTableOrOpenDetails(string $role): void
    {
        $this->signInAs([$role]);
        $this->client->request('GET', '/admin/users', ['_dt' => 'dt', 'draw' => 1]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/users/'.$this->targets['student']->id);
        self::assertResponseStatusCodeSame(403);
    }

    public function testStaffCanOpenOnlyPermittedDetails(): void
    {
        $this->signInAs([User::ROLE_STAFF]);

        foreach (UserManagementCases::targets() as $name => [, , $visible]) {
            $this->client->request('GET', '/admin/users/'.$this->targets[$name]->id);
            self::assertSame($visible ? 200 : 403, $this->client->getResponse()->getStatusCode(), $name);
            if ($visible) {
                self::assertSelectorTextContains('#user-email', $this->targets[$name]->email);
            } else {
                self::assertStringNotContainsString($this->targets[$name]->email, (string) $this->client->getResponse()->getContent());
            }
        }
    }

    public function testStaffCanOpenTheirOwnDetailsWithoutSelfBlock(): void
    {
        $staff = $this->signInAs([User::ROLE_STAFF]);
        $this->client->request('GET', '/admin/users/'.$staff->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action$="/block"]');
    }

    public function testAdminCanOpenEveryUsersDetails(): void
    {
        $this->signInAs([User::ROLE_ADMIN]);

        foreach (UserManagementCases::targets() as $name => [, $deleted]) {
            $this->client->request('GET', '/admin/users/'.$this->targets[$name]->id);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $name);
            self::assertSelectorTextSame('#user-status', $deleted ? 'Deleted' : 'Active');
        }
    }

    #[TestWith([User::ROLE_STAFF])]
    #[TestWith([User::ROLE_ADMIN])]
    public function testMissingAndMalformedIdsAreNotFound(string $role): void
    {
        $this->signInAs([$role]);
        foreach (['2147483647', '0', 'abc', '-1'] as $id) {
            $this->client->request('GET', '/admin/users/'.$id);
            self::assertResponseStatusCodeSame(404, $id);
        }
    }

    public function testAnonymousVisitorCannotOpenDetails(): void
    {
        $this->client->request('GET', '/admin/users/'.$this->targets['student']->id);
        self::assertResponseRedirects('/login');
    }

    public function testSensitiveFieldsAreNeverRendered(): void
    {
        $student = $this->targets['student'];
        $student->password = 'SENSITIVE_password';
        $student->totpSecret = 'SENSITIVE_totp';
        $student->authCode = 'SENSITIVE_code';
        $student->emailVerificationNonce = 'SENSITIVE_nonce';
        $student->pendingEmail = 'SENSITIVE_pending@example.test';
        $student->pendingEmailToken = 'SENSITIVE_token';
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->signInAs([User::ROLE_ADMIN]);
        $this->client->request('GET', '/admin/users/'.$student->id);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('SENSITIVE_', (string) $this->client->getResponse()->getContent());

        $this->table(['search' => ['value' => $student->username]]);
        self::assertStringNotContainsString('SENSITIVE_', (string) $this->client->getResponse()->getContent());
    }

    public function testDetailsLinkFromTheTableAndRejectPost(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $url = '/admin/users/'.$this->targets['student']->id;

        $result = $this->table(['search' => ['value' => $this->targets['student']->username]]);
        self::assertCount(1, $result['data']);
        self::assertStringContainsString("href='$url'", $result['data'][0]['id']);

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main a[href$="/edit"]');
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(405);
    }

    public function testStaffNavigationLinksToManageUsersOnly(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $this->client->request('GET', '/');
        self::assertSelectorTextSame('a.menu-item[href="/admin/users"]', 'Manage Users');
        self::assertSelectorNotExists('a[href="/admin"]');
        $this->client->clickLink('Manage Users');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside a[href="/admin/users"]');
        self::assertSelectorNotExists('aside a[href="/admin/facility"]');
        self::assertSelectorNotExists('aside a[href="/admin/user"]');
    }

    public function testAdminNavigationKeepsTheDashboardLink(): void
    {
        $this->signInAs([User::ROLE_ADMIN]);
        $this->client->request('GET', '/');
        self::assertSelectorExists('a.menu-item[href="/admin"]');
        self::assertSelectorNotExists('a.menu-item[href="/admin/users"]');

        $this->client->request('GET', '/admin/users');
        self::assertSelectorExists('a[href="/admin/user"]');
        self::assertSelectorExists('aside a[href="/admin/users"]');
    }

    #[TestWith(['/admin'])]
    #[TestWith(['/admin/user'])]
    #[TestWith(['/admin/user/1'])]
    #[TestWith(['/admin/author'])]
    #[TestWith(['/admin/facility'])]
    public function testOtherAdminModulesRemainAdminOnly(string $url): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
    }

    public function testStaffCannotOpenOrSubmitAnyAdminMutation(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        foreach (['admin', 'lecturer and admin'] as $name) {
            $id = $this->targets[$name]->id;
            foreach (['GET' => ['', '/edit', '/role'], 'POST' => ['/edit', '/role', '/block']] as $method => $paths) {
                foreach ($paths as $path) {
                    $this->client->request($method, '/admin/users/'.$id.$path);
                    self::assertResponseStatusCodeSame(403);
                }
            }
        }
    }

    #[TestWith([User::ROLE_STAFF, User::ROLE_STAFF])]
    #[TestWith([User::ROLE_ADMIN, User::ROLE_ADMIN])]
    public function testEligibleActorsCanCreateAccounts(string $actorRole, string $newRole): void
    {
        $this->signInAs([$actorRole]);
        $this->client->request('GET', '/admin/users/new');
        if ($actorRole === User::ROLE_STAFF) {
            self::assertSelectorNotExists('#user_registration_dto_role option[value="ROLE_ADMIN"]');
        }
        $username = $this->prefix.'_created';
        $this->client->submitForm('Create account', [
            'user_registration_dto[username]' => $username,
            'user_registration_dto[email]' => $username.'@example.test',
            'user_registration_dto[role]' => $newRole,
            'user_registration_dto[plainPassword][first]' => 'temporary-test-password',
            'user_registration_dto[plainPassword][second]' => 'temporary-test-password',
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $created = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $created);
        self::assertResponseRedirects('/admin/users/'.$created->id, 303);
        self::assertSame([$newRole], $created->roles);
        self::assertNotSame('temporary-test-password', $created->password);
    }

    public function testStaffCanRenameAndChangeANonAdminRoleButCannotGrantAdmin(): void
    {
        $this->signInAs([User::ROLE_STAFF]);
        $target = $this->targets['staff'];
        $path = '/admin/users/'.$target->id;
        $this->client->request('GET', $path.'/edit');
        $this->client->submitForm('Save changes', ['account_details_dto[username]' => $this->prefix.'_renamed'], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects($path, 303);

        $this->client->request('GET', $path.'/role');
        $this->client->submitForm('Save changes', ['form[role]' => User::ROLE_LECTURER], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects($path, 303);

        $form = $this->client->request('GET', $path.'/role')->selectButton('Save changes')->form();
        $form->disableValidation();
        $this->client->submit($form, ['form[role]' => User::ROLE_ADMIN], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(422);

        $updated = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $target->id);
        self::assertSame([User::ROLE_LECTURER], $updated->roles);
        self::assertSame($this->prefix.'_renamed', $updated->username);
        self::assertSame($target->email, $updated->email);
        self::assertSame($target->password, $updated->password);
    }

    public function testBlockingPreservesTheAccountAndRejectsOldAndNewSignIns(): void
    {
        $target = $this->targets['staff'];
        $target->password = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($target, 'blocking-test-password');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', [
            '_username' => $target->email,
            '_password' => 'blocking-test-password',
            '_remember_me' => true,
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects('/');
        $originalCookies = $this->client->getCookieJar()->all();
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->restart();
        $actor = $this->signInAs([User::ROLE_STAFF]);
        $path = '/admin/users/'.$target->id;
        $this->client->request('POST', $path.'/block');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/users/'.$actor->id.'/block');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', $path);
        $this->client->submitForm('Block account', serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects($path, 303);
        $this->client->followRedirect();
        self::assertSelectorTextSame('#user-status', 'Blocked');
        self::assertSelectorNotExists('form[action$="/block"]');
        $this->client->request('POST', $path.'/block');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $blockedBrowser = self::createClient(['debug' => false]);
        foreach ($originalCookies as $cookie) {
            $blockedBrowser->getCookieJar()->set($cookie);
        }
        $blockedBrowser->request('GET', '/account');
        self::assertResponseRedirects('/login');

        $blockedBrowser->followRedirect();
        $blockedBrowser->submitForm('Sign in', [
            '_username' => $target->email,
            '_password' => 'blocking-test-password',
        ], serverParameters: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects('/login');

        $blocked = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $target->id);
        self::assertNotNull($blocked->blockedAt);
        self::assertNull($blocked->getDeletedAt());
    }

    /** @param list<string> $roles */
    private function signInAs(array $roles): User
    {
        $actor = $this->persistUser('actor'.bin2hex(random_bytes(6)), $roles);
        $this->client->loginUser($actor, 'main');

        return $actor;
    }

    /** @param list<string> $roles */
    private function persistUser(string $prefix, array $roles, bool $deleted = false): User
    {
        $user = UserManagementCases::user($roles, $deleted);
        $user->username = $prefix.'_'.bin2hex(random_bytes(4));
        $user->email = $user->username.'@example.test';
        $user->password = 'unused';
        $user->libraryCard = null;

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{recordsTotal: int, recordsFiltered: int, data: list<array<string, string>>}
     */
    private function table(array $parameters): array
    {
        $this->client->xmlHttpRequest('GET', '/admin/users', ['_dt' => 'dt', 'draw' => 1, ...$parameters]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int, string> $values
     * @return array<string, mixed>
     */
    private function columnSearch(array $values): array
    {
        return ['columns' => array_map(static fn (string $value): array => ['search' => ['value' => $value]], $values)];
    }

    /**
     * @param callable(array{list<string>, bool, bool}): bool $matches
     * @return list<string>
     */
    private function usernames(callable $matches): array
    {
        return array_values(array_map(
            fn (string $name): string => $this->targets[$name]->username,
            array_keys(array_filter(UserManagementCases::targets(), $matches)),
        ));
    }

    private function countAllUsers(): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->count();
    }

    /** Counts in PHP so the expectation does not reuse the query predicate under test. */
    private function countStaffVisibleUsers(): int
    {
        $rows = self::getContainer()->get(EntityManagerInterface::class)
            ->createQuery('SELECT u.roles FROM '.User::class.' u')->getArrayResult();

        return count(array_filter(array_column($rows, 'roles'), static fn (array $roles): bool =>
            !in_array(User::ROLE_ADMIN, $roles, true)));
    }
}
