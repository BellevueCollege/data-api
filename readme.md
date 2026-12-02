# Bellevue College Data API

The Data API is a RESTful, primarily read-only web service for accessing Bellevue College data in JSON format.

## Documentation Endpoint 📚

- `docs/api` - The documentation endpoint for the Data API (thanks to [Scramble](https://scramble.dedoc.co/))

## API Endpoints 🌐

### Class/course data 🎓

- `api/v1/course/{CourseID}` - Return course info for given course given the CourseID
- `api/v1/course/{Subject}/{CourseNumber}` - Return course info for given course given the subject and course number
- `api/v1/courses/{Subject}` - Return active courses for a given subject
- `api/v1/courses/multiple?courses[]={courseid}&courses[]={courseid}...`

  - Uses `courses[]` query parameter in repeating fashion to specify multiple courses for which to have information returned.
- `api/v1/quarters` - Return active/viewable quarters
- `api/v1/quarter/current` - Returns the current quarter.
- `api/v1/quarter/{YearQuarterID}?format={`strm `or`yrq `}` - Return info for the specified quarter. Defaults to lookup by YRQ. STRM can be used if format is set to `strm`.
- `api/v1/subjects` - Return all subjects
- `api/v1/subjects?filter=active-credit"` - Return only active, non-CE subjects
- `api/v1/subjects/{YearQuarterID}` - Return subjects offered for specified quarter
- `api/v1/subject/{Subject}` - Return subject info for given subject (slug)
- `api/v1/classes/{YearQuarterID}/{Subject}` - Return course and class/section info offered given specified quarter and subject/department
- `api/v1/classes/{YearQuarterID}/{Subject}/{CourseNumber}` - Return specific course and section/class info given a quarter, subject/department, and course number

### Form Data ⌨️

Form Data endpoints are write-only, and accept POSTS with specific parameters and store the data for future reporting. Due to external requirements, they require HTTP Basic authentication using a Client ID and Client Key generated within the Admin interface.

- `api/v1/forms/pci/transactions` - Accepts POST of transaction data _(protected - HTTP Basic Auth)_

### Directory data 👩‍🎓👨‍🎓

- `api/v1/auth/login` - The endpoint to authenticate and retrieve a valid token so protected data endpoints can be used. _(protected)_
- `api/v1/directory/employees` - Return list of all employee usernames _(protected)_
- `api/v1/directory/employees/{part of name}` - Return a list of employee usernames that match the provided substring of name _(protected)_
- `api/v1/directory/employee/{username}` - Return employee directory information given a username _(protected)_

### People data 👩‍🎓👨‍🎓 (🔒Internal Only)

- `api/v1/internal/auth/login` - The endpoint to authenticate and retrieve a valid token so protected data endpoints can be used. _(protected)_
- `api/v1/internal/employee/{username}` - Return basic employee information given a username _(protected)_
- `api/v1/internal/student/{username}` - Return basic student information given a username _(protected)_

### Transaction data (🔒)

- `api/v1/forms/pci/transaction` - Record POSTed transaction data _(protected)_
- `api/v1/forms/pci/transaction/test` - Don't Record *(protected)*

## Admin Interface 👩‍💻 (🔒Internal Only)

There is a simple admin interface to allow creation and removal of API credentials.
It is only available on the internal subdomain.

* `admin/login` - Login interface _(protected)_

## Terminology ℹ️

For explanation on terminology/objects used in the DataAPI, [refer to the terminology documentation](terminology.md).


## Development Environment

Data API uses [Laravel Sail](https://laravel.com/docs/10.x/sail) for a local development environment. 

With [Docker](https://www.docker.com/) installed, run `./vendor/bin/sail up` to build and start the VM.

Alternativly, you can use Podman instead of docker with some additional configuration; good info on this
in [this medium article](https://medium.com/mamitech/the-shortest-path-to-replace-docker-with-podman-for-laravel-sail-b02d184a1b72)

Add these lines to your hosts file:

```
127.0.0.1 data-api.test
127.0.0.1 no.data-api.test
```

Create a local SSL certificate:

```bash
openssl req -x509 -nodes -newkey rsa:2048 -days 365 \
  -keyout docker/nginx/ssl/data-api.key \
  -out docker/nginx/ssl/data-api.crt \
  -subj "/CN=data-api.test" \
  -addext "subjectAltName=DNS:data-api.test,DNS:*.data-api.test,DNS:no.data-api.test"
```

Accept the browser certificate warning. Open `https://data-api.test`. Admin login is `https://no.data-api.test`.

### Optional: run Sail and [Local](https://localwp.com/) together

Skip this if Sail already works. If you also use Local for WordPress development, and Local reports a port conflict, add this to your local `.env`:

```
APP_PORT=8080
FORWARD_HTTPS_PORT=8443
APP_URL=https://data-api.test:8443
AZURE_REDIRECT_URI=https://no.data-api.test:8443/admin/login/callback
```

If you use Azure admin login, add that redirect URI in the Entra app registration. Restart Sail:

```
./vendor/bin/sail down
./vendor/bin/sail up -d
```

Open `https://data-api.test:8443` and `https://no.data-api.test:8443`. Accept the certificate warning.

### Testing

PHPUnit tests are grouped under `tests/Feature` (HTTP/API behavior) and `tests/Unit` (models and JSON resources). Shared helpers live in `tests/Support`; base classes live next to them in `tests/`.

#### Test types and where they live

| Kind of test | Location | What it checks | Typical base class |
| --- | --- | --- | --- |
| API / HTTP | `tests/Feature/*Test.php` | A real request to `/api/...`: status codes, authentication, permissions, and response JSON | `Tests\ApiFeatureTestCase` |
| Model logic | `tests/Unit/Models/*Test.php` | Scopes, queries, accessors, and other Eloquent behavior | `Tests\TestCase` when no database rows are needed; `Tests\DatabaseTestCase` when the test inserts or reads warehouse-shaped tables |
| API JSON shape | `tests/Unit/Http/Resources/*Test.php` | The fields and values a `JsonResource` returns (the API contract for one object) | `Tests\Support\ResourceTestCase` for resources built from in-memory models; `Tests\DatabaseTestCase` when the resource needs related rows in SQLite |

`tests/ApiFeatureTestCase.php` extends `DatabaseTestCase`, seeds a fixed clock for quarter-related data, and provides API client authentication helpers used by feature tests.

`tests/Support/SqliteWarehouseSchema.php` defines warehouse columns as `WarehouseColumn` values with a `sqlServer:` type (including length). That annotation drives both SQLite Blueprint lengths and `schema:compare`. `tests/Support/WarehouseFixtures.php` inserts common quarter, subject, and course rows for tests that need them.

#### What the suite covers

Feature tests cover public catalog endpoints (courses, subjects, quarters, class schedules), health checks, directory and login flows, internal employee and student APIs, form write endpoints, and permission boundaries between API clients. Unit tests cover model rules such as effective-dating and term filters, plus resource serialization for employees, students, courses, sections, and related payloads.

#### When to update tests

Use the table above to find the right place when behavior changes:

- Routes, controllers, middleware, or auth on an endpoint — add or update a matching file under `tests/Feature/`.
- Query or scope logic on a model — update or add a test under `tests/Unit/Models/`.
- Fields or structure in API JSON (including resources) — update or add a test under `tests/Unit/Http/Resources/`, and adjust the related feature test if the HTTP response at the wire changed too.
- Warehouse columns that tests insert or read — update `WarehouseColumn` entries in `tests/Support/SqliteWarehouseSchema.php` (including `sqlServer:` type/length), shared fixtures in `tests/Support/WarehouseFixtures.php`, and any test data in the affected Feature or Unit files.

You usually do not need test changes for documentation-only edits, comments, or styling that does not change runtime behavior.

#### Running tests

Run the full suite:

```bash
./vendor/bin/sail artisan test
```

Run a single file or method with a path or `--filter`:

```bash
./vendor/bin/sail artisan test tests/Unit/Models/SubjectTest.php
```

#### Mutation testing (local only)

[Infection](https://infection.github.io/) mutates application code under `app/` and checks whether the PHPUnit suite catches the change. Config lives in `infection.json5`. This is a local quality check only — it is not run in Azure Pipelines.

Run the full mutation suite (always serial; tests share one SQLite file):

```bash
./vendor/bin/sail composer test:mutation
```

Optional: limit Infection to one file after hardening tests for that area:

```bash
./vendor/bin/sail php vendor/bin/infection --threads=1 --filter=app/Path/To/File.php
```

Logs write under `storage/logs/` (`infection.log`, `infection.html`, `infection-summary.log`). Copy that folder aside before a filtered re-run if you need to keep a baseline. Thresholds (`minMsi` / `minCoveredMsi`) are in `infection.json5`; do not treat a filtered score as comparable to a full-app run.

#### Test database safety

The project uses PHPUnit. `phpunit.xml` forces `APP_ENV=testing` and forces every application database driver and database name onto SQLite (`database/testing.sqlite`), even when your shell already has warehouse connection variables exported.

`tests/TestCase.php` verifies that every configured connection uses the SQLite driver before `RefreshDatabase` or the parallel-testing database switch opens a connection. If any connection is not SQLite, the test run fails immediately and does not query a database.

Tests that need warehouse-shaped data extend `tests/DatabaseTestCase.php`, which runs Laravel migrations and rebuilds SQL Server view names as local SQLite tables via `tests/Support/SqliteWarehouseSchema.php`. Inserts in tests—including `DB::connection('ods')`—write only to `database/testing.sqlite`, not to production or development warehouse databases.

#### Warehouse schema check (developer machine)

`php artisan schema:compare` checks that each annotated warehouse column still exists on SQL Server with the expected type and length (for example `nvarchar(50)`). Initial annotations are guesses—run the command against your allowed host and correct any `sqlServer:` values it reports. Updating an annotation also updates the SQLite declared length on the next test rebuild. SQLite does not hard-enforce those lengths at insert time.

`da` tables are checked for column **names** only (from migrations). The command does not dump full warehouse schemas or write files.

```bash
./vendor/bin/sail artisan schema:compare
```

Requires `APP_ENV=local` and a non-empty `SCHEMA_COMPARE_ALLOWED_HOSTS` list matching your `.env` warehouse hosts. Not run in Azure Pipelines.

#### Continuous integration

[azure-pipelines.yml](azure-pipelines.yml) extends [bc-laravel-devops-templates](https://github.com/BellevueCollege/bc-laravel-devops-templates): optional **Test** (Sail + `./vendor/bin/sail artisan test`, JUnit on the **Tests** tab), **Build** (release artifact), and **DeployTest** to **ApacheTest-C** on push to `trunk` or PRs targeting `trunk` / `hotfix-*` / `release-*`. All other PRs run Test and Build only. [phpunit.xml](phpunit.xml) supplies test environment settings; the agent does not use warehouse credentials.

Register the pipeline in Azure DevOps as **`data-api`** (must match [azure-pipelines-release.yml](azure-pipelines-release.yml) `resources.pipelines[].source`). [azure-pipelines-release.yml](azure-pipelines-release.yml) deploys production on `v*` tags. Use Library groups **Data API Test** / **Data API Prod** for Replace Tokens. Default branch should be **`trunk`** before production cutover (rename from `master` in GitHub/ADO first).

### Upgrade Considerations

When upgrading to a new version of PHP, the Dockerfile may need to be updated as well.
Lines 28 and 46 of `/docker/8.1/Dockerfile` were added in order to add SQL Server support.
## Build Status 🚀

| Trunk                                                                                                                                                                     | Dev                                                                                                                                                                    |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| [![Build status](https://dev.azure.com/bcintegration/data-api/_apis/build/status/data-api-master)](https://dev.azure.com/bcintegration/data-api/_build/latest?definitionId=20) | [![Build status](https://dev.azure.com/bcintegration/data-api/_apis/build/status/data-api-dev)](https://dev.azure.com/bcintegration/data-api/_build/latest?definitionId=19) |

## Configuration 🛠️

### Azure Entra ID
Make sure to set the following environment variables:

- `AZURE_CLIENT_ID` - The client ID of the Azure Entra ID application
- `AZURE_CLIENT_SECRET` - The client secret of the Azure Entra ID application
- `AZURE_TENANT_ID` - The tenant ID of the Azure Entra ID application
- `AZURE_REDIRECT_URI` - The redirect URI of the Azure Entra ID application (e.g. `https://no.data-api.test/admin/login/callback`)
