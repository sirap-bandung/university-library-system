University Library Management System
====================================

This is a library management system oriented for universities built in PHP with the Symfony framework.

It features:
- Book metadata management
- Book browsing
- Book inventory management
- Borrowing and returns
- Late returns reminders
- Automatic late fee
- Membership management
- Facility management
- Enquiries / Feedback management

Book metadata is designed similar to [BookBrainz](https://bookbrainz.org/) schema.

<small>This is part of the Integrative Programming assignment</small>

Requirements
------------

### Development

<small>devcontainers docs still wip</small>

- [Docker & Docker compose](https://docs.docker.com/engine/)
- [PHP 8.5](https://www.php.net/)
- [xdebug](https://xdebug.org/)
- [composer](https://getcomposer.org/)

### Production

- [Docker & Docker compose](https://docs.docker.com/engine/)

Running the application
-----------------------

### Configuration

Copy the [.env.example](.env.example) file into a .env file and change the values to fit the configuration.

### Usage

Run the compose with Docker.

#### Development (with debug flags and hot reload)

```shell
docker compose -f docker-compose.yaml -f docker-compose.dev.yaml up -d
```

#### Production

```shell
docker compose -f docker-compose.yaml -f docker-compose.prod.yaml up -d
```

#### Authentication tests

If Symfony cannot write to the test cache on a Windows bind-mounted checkout,
set `APP_TEST_CACHE_DIR` to a private, writable directory for the test run.
In PowerShell, for a host-side run:

```powershell
$env:APP_TEST_CACHE_DIR = Join-Path ([IO.Path]::GetTempPath()) ('ulibrary-test-' + [guid]::NewGuid())
```

Use the development stack. In its MariaDB service, provision a dedicated
database such as `library_auth_test` and a database user with access only to
that database. Set `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD` in your
local shell. Doctrine appends `_test` in the test environment, so pass
`library_auth` as the base name. The commands below use Redis logical database
1. Reserve it for this test suite on the development Redis service.

```powershell
$composeFiles = @('-f', 'docker-compose.yaml', '-f', 'docker-compose.dev.yaml')
$testEnv = @(
    '-e', 'APP_ENV=test',
    '-e', 'DATABASE_NAME=library_auth',
    '-e', "DATABASE_USER=$env:TEST_DATABASE_USER",
    '-e', "DATABASE_PASSWORD=$env:TEST_DATABASE_PASSWORD",
    '-e', 'REDIS_URL=redis://redis:6379/1'
)
docker compose @composeFiles exec @testEnv php php bin/console dbal:run-sql 'SELECT DATABASE()' --env=test
```

Confirm the query returns `library_auth_test` before applying migrations.

```powershell
docker compose @composeFiles exec @testEnv php php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose @composeFiles exec @testEnv php sh -ec 'export APP_TEST_CACHE_DIR=$(mktemp -d /tmp/ulibrary-test.XXXXXX); php bin/phpunit --filter=AuthenticationTest\|RegistrationTest'
```

Contributing
------------

See [CONTRIBUTING.md](./CONTRIBUTING.md) for detailed instructions on setting up a local environment for development and contribution.
