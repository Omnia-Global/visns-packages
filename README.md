# Visns Packages

A comprehensive Laravel package that provides enhanced authentication, file management, two-factor authentication, and report building capabilities for Laravel applications.

## Table of Contents

-   [Visns Packages](#visns-packages)
    -   [Table of Contents](#table-of-contents)
    -   [Installation](#installation)
    -   [Features](#features)
    -   [Database Migrations](#database-migrations)
        -   [User Table Migrations](#user-table-migrations)
        -   [File Table Migrations](#file-table-migrations)
        -   [Report Builder Migrations](#report-builder-migrations)
    -   [Authentication System](#authentication-system)
        -   [Basic Authentication](#basic-authentication)
        -   [Two-Factor Authentication (2FA)](#two-factor-authentication-2fa)
            -   [Setup](#setup)
            -   [Authentication Flow with 2FA](#authentication-flow-with-2fa)
            -   [Remember Me for 2FA](#remember-me-for-2fa)
            -   [Managing 2FA](#managing-2fa)
        -   [Social Authentication](#social-authentication)
        -   [API Authentication](#api-authentication)
    -   [Auth Platform Modules](#auth-platform-modules)
        -   [Login extension points](#login-extension-points)
        -   [Password reset: resolver, link and hooks](#password-reset-resolver-link-and-hooks)
        -   [Sessions and CSRF across a login](#sessions-and-csrf-across-a-login)
        -   [Remember me](#remember-me)
        -   [Two-factor: the code channel](#two-factor-the-code-channel)
        -   [Passwordless OTP login](#passwordless-otp-login)
        -   [Staff impersonation](#staff-impersonation)
        -   [Zoom Phone call queue pop](#zoom-phone-call-queue-pop)
        -   [Vault (staff password manager)](#vault-staff-password-manager)
        -   [Messaging (SMS)](#messaging-sms)
        -   [Billing (Stripe subscriptions)](#billing-stripe-subscriptions)
        -   [Middleware aliases](#middleware-aliases)
        -   [Testing](#testing)
    -   [File Management](#file-management)
    -   [User Model](#user-model)
        -   [Using the Package User Model](#using-the-package-user-model)
            -   [Option 1: Use the Package User Model Directly](#option-1-use-the-package-user-model-directly)
            -   [Option 2: Use the UsePackageUser Trait](#option-2-use-the-usepackageuser-trait)
            -   [Dynamic Relationships](#dynamic-relationships)
    -   [User Management](#user-management)
        -   [Disabling Users](#disabling-users)
        -   [User Management API](#user-management-api)
    -   [Role \& Permission Management](#role--permission-management)
        -   [Permission Management](#permission-management)
        -   [Role Management](#role-management)
    -   [Report Builder](#report-builder)
        -   [Database Schema Exploration](#database-schema-exploration)
        -   [Report Configuration](#report-configuration)
        -   [Executing Reports](#executing-reports)
        -   [Exporting Reports](#exporting-reports)
        -   [Saving and Managing Reports](#saving-and-managing-reports)
    -   [PDF Generation](#pdf-generation)
        -   [Generating PDFs from Views](#generating-pdfs-from-views)
        -   [Generating PDFs from HTML](#generating-pdfs-from-html)
        -   [Custom PDF Options](#custom-pdf-options)
        -   [Generating Proposal PDFs with Headers](#generating-proposal-pdfs-with-headers)
    -   [Proposal System \& Branding Profiles](#proposal-system--branding-profiles)
        -   [Branding Profiles](#branding-profiles)
        -   [Proposal Assembly Service](#proposal-assembly-service)
        -   [PDF Controller Enhancements](#pdf-controller-enhancements)
        -   [Styling Optimizations](#styling-optimizations)
        -   [Frontend Integration](#frontend-integration)
        -   [Database Migrations](#database-migrations)
        -   [Configuration Options](#configuration-options)
        -   [API Endpoints](#api-endpoints)
        -   [Development Commands](#development-commands)
    -   [Dynamic Controller](#dynamic-controller)
        -   [Basic Usage](#basic-usage)
        -   [Filtering](#filtering)
            -   [Available Filter Operators](#available-filter-operators)
            -   [OR Conditions with orKey](#or-conditions-with-orkey)
            -   [Relationship Filtering with whereHas](#relationship-filtering-with-wherehas)
            -   [Combining OR Conditions with Relationships](#combining-or-conditions-with-relationships)
        -   [Model Merging](#model-merging)
            -   [Basic Merge](#basic-merge)
            -   [Advanced Merge Options](#advanced-merge-options)
            -   [Relationship Handling](#relationship-handling)
            -   [API Access](#api-access)
    -   [Configuration](#configuration)
        -   [Environment Variables](#environment-variables)
        -   [Package Configuration](#package-configuration)
        -   [Automatic Route Registration](#automatic-route-registration)
            -   [Authentication Routes](#authentication-routes)
            -   [User Routes](#user-routes)
            -   [File Management Routes](#file-management-routes)
            -   [Permission Management Routes](#permission-management-routes)
            -   [Role Management Routes](#role-management-routes)
            -   [Report Builder Routes](#report-builder-routes)
            -   [PDF Generation Routes](#pdf-generation-routes)
            -   [Model Merge Routes](#model-merge-routes)
            -   [Social Authentication Routes](#social-authentication-routes)
            -   [API Routes](#api-routes)
    -   [License](#license)

## Installation

You can install the package via composer:

```bash
composer require visnsstudio/visns-packages
```

### Local Development Setup

For local development, you'll need to set up the package as a local dependency. Add the following to your project's `composer.json` file in the `repositories` section:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../visns-packages",
            "options": {
                "symlink": true
            }
        }
    ]
}
```

Then install the package:

```bash
composer require visnsstudio/visns-packages @dev
```

After installation, publish the migrations:

```bash
php artisan visns:publish-migrations
```

Or using Laravel's vendor:publish command:

```bash
php artisan vendor:publish --tag=visns-packages-migrations
```

Optionally, publish the seeders:

```bash
php artisan vendor:publish --tag=visns-packages-seeders
```

Optionally, publish the configuration file:

```bash
php artisan vendor:publish --tag=visns-packages-config
```

Then run the migrations:

```bash
php artisan migrate
```

## Features

-   **Enhanced Authentication System**

    -   Username/email login support
    -   User registration
    -   Password reset functionality
    -   Social authentication integration with Laravel Socialite
    -   Two-factor authentication (2FA)
    -   API token authentication

-   **Auth Platform Modules** (opt-in, 4.3.0)

    -   Pluggable user resolver, pre-login gates and post-login hooks
    -   Second two-factor driver: single-use numeric codes over your own channel
    -   Passwordless OTP login
    -   Staff impersonation of a client account, with an audit log
    -   Zoom Phone call queue pop (webhook, live state, broadcast, settings)

-   **Vault** (opt-in, 4.4.0)

    -   Staff password manager: encrypted passwords, TOTP seeds and notes
    -   Shared and private entries, gated by two permissions
    -   Password re-confirmation before any secret is revealed
    -   Access log, plus key-rotation and log-prune commands

-   **Messaging (SMS)** (opt-in, 4.5.0)

    -   Virtual SMS inbox/outbox on the practice's own numbers ("lines")
    -   Pluggable transport: null (inert), log (dev, replies to itself), Zoom
    -   Threads with per-user unread counts, search, archiving and templates
    -   Live per-line broadcast, client matching through the same hook as the call pop

-   **File Management**

    -   Polymorphic file relationships
    -   File uploads and storage
    -   File metadata management

-   **User Model & Management**

    -   Standardized User model for all projects
    -   User trait for extending functionality
    -   User profiles
    -   Two-factor authentication management
    -   Notification handling

-   **Role & Permission Management**

    -   Role-based access control
    -   Permission management
    -   User role assignment

-   **Report Builder**

    -   Database schema exploration
    -   Custom report creation with table joins and filters
    -   SQL query generation and execution
    -   Export reports to CSV, Excel (XLSX), and PDF formats
    -   Report saving and management

-   **PDF Generation**

    -   Generate PDFs from Laravel views
    -   Generate PDFs from HTML content
    -   Customizable paper size and orientation
    -   Support for custom PDF options

-   **Proposal System & Branding Profiles**

    -   Professional proposal PDF generation with headers
    -   Company branding profiles with logo, colors, and fonts
    -   Configurable header content (phone, email, website, address, ABN)
    -   S3 logo support with automatic local caching for PDF compatibility
    -   Template-based proposal assembly with dynamic variables
    -   Multi-page support with headers on every page except cover
    -   React components for branding profile management

-   **Dynamic Controller**

    -   Automatic model detection from URL
    -   Advanced filtering with multiple operators
    -   OR conditions with `orKey` parameter
    -   Relationship filtering with `whereHas`
    -   **Intelligent Relationship Sorting** - Sort by related model fields using dot notation
    -   **JSON Field Sorting** - Sort by data within JSON columns
    -   Subquery-based sorting that preserves eager loading performance

## Database Migrations

### User Table Migrations

This package includes migrations that add necessary fields to the users table for enhanced authentication and 2FA support. The migrations check if fields exist before adding them, making them safe to run on existing databases.

**Added fields:**

-   `username` - Alternative login identifier
-   `provider`, `provider_id`, `provider_token`, `provider_refresh_token` - For social authentication
-   `two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at` - For two-factor authentication
-   `disabled` - Boolean flag to disable user accounts and prevent login

Update your User model's `$fillable` array to include these fields:

```php
protected $fillable = [
    'name',
    'email',
    'password',
    'username',
    'provider',
    'provider_id',
    'provider_token',
    'provider_refresh_token',
    'two_factor_secret',
    'two_factor_recovery_codes',
    'two_factor_confirmed_at',
    'disabled',
];

protected $casts = [
    'email_verified_at' => 'datetime',
    'two_factor_confirmed_at' => 'datetime',
    'disabled' => 'boolean',
];
```

### File Table Migrations

The package also includes migrations for a `files` table that supports polymorphic relationships with any model in your application.

**File table fields:**

-   `fileable_id`, `fileable_type`, `fileable_field` - For polymorphic relationships
-   `file_path`, `file_name`, `file_extension`, `file_size` - File metadata
-   `file_title`, `file_description`, `sort_order` - Additional metadata

If you're using the File model, ensure it has these fields in the `$fillable` array:

```php
protected $fillable = [
    'fileable_id',
    'fileable_field',
    'fileable_type',
    'file_path',
    'file_name',
    'file_extension',
    'file_size',
    'file_title',
    'file_description',
    'sort_order',
];
```

### Report Builder Migrations

The package includes migrations for a `report_builders` table that stores custom report configurations.

**Report Builder table fields:**

-   `label` - Name of the report
-   `detail` - JSON field storing the report configuration (tables, columns, joins, filters, etc.)
-   `user_id` - User who created the report
-   `is_public` - Whether the report is public or private

The ReportBuilder model has these fields in the `$fillable` array and appropriate casts:

```php
protected $fillable = [
    'label',
    'detail',
    'user_id',
    'is_public',
];

protected $casts = [
    'detail' => 'array',
    'is_public' => 'boolean',
];
```

## Authentication System

### Basic Authentication

The package provides an `AuthController` with methods for handling user authentication:

-   `authenticate` - Handles login with username or email
-   `register` - Registers a new user
-   `logout` - Handles user logout
-   `forgot` - Initiates password reset
-   `reset` - Completes password reset

### Two-Factor Authentication (2FA)

The package provides built-in two-factor authentication using Google Authenticator, Microsoft Authenticator, or any other TOTP-compatible app:

#### Setup

To use two-factor authentication, ensure your User model has the necessary fields:

```php
protected $fillable = [
    // ... other fields
    'two_factor_secret',
    'two_factor_recovery_codes',
    'two_factor_confirmed_at',
];
```

The package uses Google2FA for generating and validating two-factor authentication codes. It provides all the controllers and functionality needed to enable, confirm, and validate 2FA codes without requiring any additional packages. By default, the name that appears in authenticator apps is "Laravel", but you can customize this by setting the `2fa_app_name` option in the configuration file.

#### Authentication Flow with 2FA

The `AuthController` has been enhanced to support 2FA:

-   `authenticate` - Checks if 2FA is required after validating credentials
-   `twoFactorChallenge` - Shows the 2FA challenge page
-   `twoFactorAuthenticate` - Validates the 2FA code and completes login

#### Remember Me for 2FA

The package includes a "Remember Me" feature for two-factor authentication that allows users to skip 2FA prompts for 30 days on trusted devices:

-   When authenticating with 2FA, users can check a "Remember this device" option
-   The system will create a device-specific token that expires after 30 days
-   On subsequent logins from the same device, 2FA verification will be skipped until the token expires

This feature works for both web and API authentication flows.

Add these routes to your application:

```php
// Web routes
Route::post('/login', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'authenticate',
])->name('login');
Route::get('/two-factor-challenge', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'twoFactorChallenge',
])->name('two-factor.challenge');
Route::post('/two-factor-challenge', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'twoFactorAuthenticate',
])->name('two-factor.authenticate');
```

When submitting the 2FA code, include a `remember` parameter to enable the "Remember Me" feature:

```javascript
// Example frontend code (using fetch API)
fetch('/two-factor-challenge', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrfToken,
    },
    body: JSON.stringify({
        code: '123456', // The 2FA code from authenticator app
        remember: true, // Enable 30-day remember for this device
    }),
});
```

#### Managing 2FA

The `UserController` provides methods for managing 2FA:

-   `enableTwoFactorAuth` - Enables 2FA and returns QR code and recovery codes
-   `confirmTwoFactorAuth` - Confirms 2FA setup by validating the first code
-   `disableTwoFactorAuth` - Disables 2FA
-   `regenerateRecoveryCodes` - Generates new recovery codes
-   `getTwoFactorStatus` - Gets current 2FA status

Add these routes to your application:

```php
// Web routes (protected by auth middleware)
Route::middleware(['auth'])->group(function () {
    Route::post('/user/two-factor-auth', [
        \Visnsstudio\VisnsPackages\Controllers\UserController::class,
        'enableTwoFactorAuth',
    ])->name('user.two-factor.enable');

    Route::post('/user/two-factor-auth/confirm', [
        \Visnsstudio\VisnsPackages\Controllers\UserController::class,
        'confirmTwoFactorAuth',
    ])->name('user.two-factor.confirm');

    Route::delete('/user/two-factor-auth', [
        \Visnsstudio\VisnsPackages\Controllers\UserController::class,
        'disableTwoFactorAuth',
    ])->name('user.two-factor.disable');

    Route::post('/user/two-factor-auth/recovery-codes', [
        \Visnsstudio\VisnsPackages\Controllers\UserController::class,
        'regenerateRecoveryCodes',
    ])->name('user.two-factor.recovery-codes');

    Route::get('/user/two-factor-auth', [
        \Visnsstudio\VisnsPackages\Controllers\UserController::class,
        'getTwoFactorStatus',
    ])->name('user.two-factor.status');
});
```

### Social Authentication

The package integrates with Laravel Socialite to provide social authentication:

-   `redirectToProvider` - Redirects the user to the OAuth provider (like Google, Facebook, Azure, etc.)
-   `handleProviderCallback` - Handles the callback from the OAuth provider and logs the user in

To use social authentication, you need to install Laravel Socialite and configure your OAuth providers in `config/services.php`. The package automatically registers the necessary routes.

### API Authentication

The package supports API authentication with or without 2FA:

-   `login_api` - Handles API login and returns tokens
-   `register` - Registers a new user and returns a token
-   `twoFactorAuthenticateApi` - Handles 2FA for API requests

Add these routes to your application:

```php
// API routes
Route::post('/api/login', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'login_api',
]);
Route::post('/api/register', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'register',
]);
Route::post('/api/two-factor-challenge', [
    \Visnsstudio\VisnsPackages\Controllers\AuthController::class,
    'twoFactorAuthenticateApi',
]);
```

For user registration via API:

```javascript
// Example API client code for registration
axios
    .post('/api/register', {
        name: 'John Doe',
        email: 'john@example.com',
        username: 'johndoe',
        password: 'password123',
        password_confirmation: 'password123',
    })
    .then((response) => {
        // Response contains the user object and API token
        const token = response.data.id;
        const user = response.data.user;
    });
```

For API authentication with 2FA remember feature:

```javascript
// Example API client code
axios.post('/api/two-factor-challenge', {
    user_id: userId, // The user ID returned from login_api
    code: '123456', // The 2FA code from authenticator app
    remember: true, // Enable 30-day remember for this device
    device_identifier: 'my-mobile-app-unique-id', // Optional device identifier
});
```

The response carries `two_factor_remember_token` alongside `id`. Keep it and
send it back as `two_factor_remember_token` on the next `POST /api/login` (with
the same `device_identifier`) to skip the challenge; a browser gets the same
token in the HttpOnly `visns_2fa_remember` cookie instead. Only its SHA-256 is
stored. The `device_identifier` is an additional condition, never the proof; if
not provided, one is derived from the user agent and IP address.

## Auth Platform Modules

Four modules added in 4.3.0. **Everything here is opt-in.** The authentication
changes default to exactly what the package did before, and the three new
modules ship disabled — upgrading without touching your config changes nothing.

All of it is driven from `config/visns-packages.php`; publish it with

```bash
php artisan vendor:publish --tag=visns-packages-config
```

A note that applies to every module: nothing in this package reads `env()` at
runtime any more. `env()` returns `null` once `php artisan config:cache` has
run, which is the state production runs in — so a value read that way works in
development and silently evaporates on deploy. Everything comes from config,
which reads env once, at load. If you have been setting `FRONT_END_URL`,
`MAIL_TO_DEV`, `ALLOW_MULTIPLE_SESSIONS`, `DEFAULT_USER_ROLE` or `FRONTEND_URL`
in `.env`, they still work; they are now read through `visns-packages.auth.*`.

### Login extension points

The login flow can be bent to an application's rules without forking the
controller.

| Config key | What it takes | Default |
| --- | --- | --- |
| `auth.user_resolver` | invokable `($identifier, $request): ?User` | email-or-username lookup |
| `auth.pre_login_gates` | array of invokables `($user, $request): ?Response` | none |
| `auth.post_login_hooks` | array of invokables `($user, $request): void` | none |
| `auth.run_gates_before_credential_check` | bool | `false` |
| `auth.filter_previous` | bool | `true` |
| `auth.messages.*` | string map | the package's current strings |
| `auth.logout_response` | array | `['message' => 'Successfully logged out']` |
| `auth.user_model` | class name | `visns-packages.user_model` |

A **gate** runs once the account has been found and returns either `null` ("carry
on") or a Response, which goes to the client untouched — status code, body and
all. Gates run *after* the password check by default, so a gate cannot be used
to probe which accounts exist; set `run_gates_before_credential_check` if your
rule has to apply before the password is looked at.

```php
// config/visns-packages.php
'auth' => [
    'user_resolver' => \App\Auth\PortalUserResolver::class,
    'pre_login_gates' => [\App\Auth\RejectInactiveClients::class],
    'post_login_hooks' => [\App\Auth\StampLastLogin::class],
],
```

```php
class RejectInactiveClients
{
    public function __invoke($user, Request $request)
    {
        return $user->contact?->isInactive
            ? response()->json(['error' => 'Your account is currently inactive.'], 403)
            : null;
    }
}
```

**Password reset mail.** `forgot()` has always built the application's
`GenericMail` as `($content, $fromAddress, $subject)` — the from-address in the
title slot. That call is preserved as the default, because applications have
built their mailable around it. To use a sane signature, configure either:

```php
'auth' => [
    // new $mailable($content, $subject, [])
    'reset_mailable' => \App\Mail\GenericMail::class,
    'reset_subject'  => 'Acme - Password Reset Request',

    // or, for any signature at all:
    'reset_mail_factory' => fn ($content, $subject) => new \App\Mail\Reset($subject, $content),
],
```

### Password reset: resolver, link and hooks

`forgot()` and `reset()` originally assumed one account, one address, one link
shape. Four keys lift each of those assumptions; all four default to exactly what
the endpoints did before.

| Config key | What it takes | Default |
| --- | --- | --- |
| `auth.reset_user_resolver` | invokable `($email, $request): ?User` | match on the `email` column |
| `auth.reset_key_by_resolved_email` | bool | `false` (store the typed address) |
| `auth.reset_url_builder` | invokable `($user, $token, $request): string` | `{app_url\|front_end_url}/verify/{token}` |
| `auth.after_reset_hooks` | array of invokables `($user, $plainPassword)` | none |

The **resolver** is used by *both* halves: `forgot()` asks it which account a
typed address belongs to, and `reset()` asks it which account the address stored
on the token row belongs to. Using one resolver for both is what stops the two
halves of a single reset disagreeing about whose password is being changed.

> **If you set a resolver, set `reset_key_by_resolved_email` too.** The row is
> keyed on the typed address by default. That is only correct while the typed
> address *is* the account's address — the moment a resolver looks past it, the
> row records something `reset()` cannot match an account back to, and every
> token it issues is dead on arrival. The default stays `false` purely so
> existing installs are untouched.

The **URL builder** owns the whole link, so a token can be a query parameter, a
different host, anything:

```php
'auth' => [
    'reset_user_resolver' => \App\Auth\ContactEmailResolver::class,
    'reset_key_by_resolved_email' => true,
    'reset_url_builder' => \App\Auth\PortalResetUrl::class,
    'after_reset_hooks' => [\App\Auth\MirrorPasswordToContact::class],
],
```

```php
class PortalResetUrl
{
    public function __invoke($user, string $token, Request $request): string
    {
        $base = rtrim(config('portal.url'), '/') . '/verify/';

        return $request->input('portal') === 'true'
            ? $base . '?code=' . $token   // portal reads it from the query string
            : $base . $token;             // CRM reads it from the path
    }
}
```

**After-reset hooks** run once the new password is saved, for mirroring it onto a
second record. They are handed the **plaintext** password, because a mirror
usually has to hash it its own way — which makes a hook one of the few places a
plaintext credential exists. Never log, return or persist it unhashed.

Two related fixes while you are here: a token row whose stored address no longer
resolves to an account now answers the same "token is no longer valid" message
instead of dereferencing null and 500-ing; and the spent row is deleted by the
**row's** address rather than the resolved account's, so a token cannot survive
its own use when the two differ.

### Sessions and CSRF across a login

**Every stateful auth response carries the live, post-login CSRF token. Resync
your meta tag from it — this is the contract, not a convenience.**

| Response | Carries |
| --- | --- |
| `POST /login/authenticate` — success, failure, and `requires_two_factor` | `csrf_token` |
| `POST /login/two-factor-challenge` — code driver | `csrf_token` |

The API endpoints do not: they are stateless and have no session.

**Why you have to.** Laravel rotates the session on login, and what it rotates
changed between majors:

| | `SessionGuard::updateSession()` | Rotates |
| --- | --- | --- |
| Laravel ≤ 11 | `session->migrate(true)` | session id |
| Laravel ≥ 12 | `session->regenerate(true)` | session id **and CSRF token** |

This package supports `>=11` and fights neither. The Laravel 12 change is
deliberate framework security — a privilege change should not leave the old CSRF
token valid — so suppressing it would be trading a real protection for
convenience.

The consequence is real, and it is how this was first reported: a single-page app
that shows the 2FA prompt **without reloading** still holds the
`<meta csrf-token>` it rendered before the challenge. On Laravel 12 that token is
dead the moment the challenge completes, so the page's next burst of POSTs all
return **419 CSRF token mismatch** — while its GETs carry on working, which is
what makes it look intermittent rather than broken.

So the frontend must do one of:

```js
// after POST /login/authenticate and POST /login/two-factor-challenge
if (data.csrf_token) {
    document
        .querySelector('meta[name="csrf-token"]')
        ?.setAttribute('content', data.csrf_token);
    // and whatever your HTTP client caches, e.g.
    axios.defaults.headers.common['X-CSRF-TOKEN'] = data.csrf_token;
}
```

…or hard-reload after login. Resyncing is cheaper and is what the field is for.
Nothing is disclosed by returning it: the token is already rendered into the page
being answered.

**Session fixation is unaffected.** The session id rotates at every privilege
change — the plain login, and again when a 2FA challenge completes — so an id an
attacker planted beforehand never survives. This package adds no rotation of its
own on top of the framework's, and `logout()` still calls `regenerateToken()`
explicitly, because there a fresh token is the entire point.

### Remember me

The login screens have always sent `remember`, and these endpoints have always
accepted it — and then dropped it. Nothing reached the session guard, so no
recaller cookie was ever issued and the tick box did nothing at all.

```php
'auth' => ['remember_enabled' => true],
```

Off by default. Switching it on lengthens how long a session survives on every
machine a user ticks the box on — a security posture decision, not a bug fix,
and not something that should happen to an application merely because it
upgraded. Needs the standard Laravel `remember_token` column on the users table.

**One source of truth: the original login.** The choice is read from the request
that proved the password, stashed in the session under
`auth.two_factor.remember`, and applied when the login actually completes:

| Path | Where `remember` is read |
| --- | --- |
| plain login (no 2FA) | the `authenticate()` request |
| code-driver challenge | the session stash from `authenticate()` |
| TOTP challenge | the session stash from `authenticate()` |
| API login / API challenge | not applied — token clients have no recaller |

A challenge request's own `remember` field is **ignored** for this. By the time
the challenge is answered the caller is only half authenticated, so its body must
not be able to extend the session's lifetime; the stash is what makes a tampered
challenge POST unable to widen it. The stash is consumed on use and dropped if
the challenge is abandoned.

> **`remember` means two different things on the challenge endpoint.** This
> feature (recaller cookie, `remember_enabled`) reads the *session*.
> Remember-this-device (skipping the 2FA challenge next time,
> `two_factor.remember_device`, stored in the package's own table) reads the
> *challenge request*, and always has — that one is legitimately about the
> browser answering the challenge, so it can only be decided there. Turning on
> `remember_enabled` does not change it.

Interplay handled, with tests pinning each:

- **`logoutOtherDevices()`** rehashes the password, and the recaller embeds a
  slice of that hash. The login happens first so the recaller is queued, then the
  rehash re-queues it off the new hash — otherwise "remember me" would silently
  stop working on the next visit.
- **`session()->regenerate()`** in the 2FA completion rotates the session id; the
  recaller lives on the cookie jar and is unaffected.
- **`logout()`** clears it — Laravel queues a forget-cookie *and* cycles the
  stored token, so a copy taken off the wire is worthless too.
- **A model that cannot store a remember token** (missing migration, or an
  `Authenticatable` opting out) logs a warning and logs in without a recaller. A
  missing column costs the tick box, not the login.

### Two-factor: the code channel

Alongside the existing authenticator-app flow there is now a driver that sends a
one-time numeric code through a channel your application owns.

```php
'auth' => ['two_factor' => [
    'driver'  => 'code',            // 'totp' (default) | 'code'
    'trigger' => 'ip_change',       // 'always' (default) | 'ip_change' | 'never'
    'expiry_minutes' => 15,
    'message_template' => 'Your Acme verification code is: {code}',
    'sender' => \App\Auth\SmsCodeSender::class,
]],
```

`trigger` is **only ever evaluated in production** — outside it 2FA is skipped,
which is what both the TOTP flow and the SMS flow it replaces have always done.
`ip_change` compares the request IP to `two_factor.ip_column`
(`last_logged_ip_address` by default), which is why the post-login IP hook
matters: without something writing that column, every login looks like a new
address.

Bind a sender — the package generates, stores, verifies and expires the code;
how it reaches the human is yours:

```php
use Visnsstudio\VisnsPackages\Contracts\TwoFactorCodeSender;

class SmsCodeSender implements TwoFactorCodeSender
{
    public function send(object $user, string $code, string $message): void
    {
        // $message is the rendered template plus the "\n\n@host #code"
        // autofill trailer that lets iOS/Android offer the code.
        $this->gateway->send($user->mobile, $message);
    }
}
```

Flow:

| Step | Endpoint | Body |
| --- | --- | --- |
| 1 | `POST /login/authenticate` | answers `{error:'', user:null, requires_two_factor:true}` and sends the code; **does not log in** |
| 2 | `POST /login/two-factor-challenge` | `{code, previous_url, remember}` → completes the login |
| 3 | `POST /login/two-factor-resend` | re-issues and re-sends, invalidating the previous code |

The code is **consumed on use** — nulled the moment it works — so an intercepted
SMS cannot be replayed. A code that could not be delivered refuses the login
rather than letting it through. Remember-this-device is off for this driver
unless `two_factor.remember_device` is set: an SMS code is tied to the phone,
not the browser.

The TOTP path, including `TwoFactorRememberToken`, is untouched.

### Passwordless OTP login

A contact detail is exchanged for a one-time code, and the code for a Sanctum
token. Two unauthenticated endpoints, so the module is off until you ask:

```php
'otp' => [
    'enabled' => true,
    'contact_resolver' => \App\Auth\CompanyContactResolver::class,
    'sender' => \App\Auth\PortalOtpSender::class,
    'token_name' => 'portal-token',
    'user_foreign_key' => 'company_contact_id',
],
```

Endpoints (URIs configurable): `POST /api/auth/request-otp` and
`POST /api/auth/login-otp`.

Rules, all configurable: 6 digits from the CSPRNG, stored bcrypt-hashed, 5-minute
expiry, 3 attempts per code, 2-minute resend cooldown. Outside production the
code can come back in the response as `dev_otp` so staging needs no SMS
gateway — opt in with `otp.expose_code_outside_production` (off by default since
4.17.4). An unknown address and a contact with no portal account get the same
404 answer.

Two things you supply. A **contact resolver**, because which record a contact
string maps to is application knowledge (`Visnsstudio\VisnsPackages\Contracts\OtpContactResolver`
— `__invoke`, `matchedMethod`, `maskedContact`); the bundled default searches the
user table on email/username/mobile. And an **OtpSender** (`send($contact,
$method, $code)`), which decides from the matched method whether that means an
email or an SMS.

`minimal_response: true` on the login call returns the whitelisted payload from
`auth.minimal_user` instead of the model — for callers keeping the user in a
cookie, which has a 4KB limit the full model does not fit inside.

> **Set `otp.consume_on_success => true` unless you have a reason not to.**
> With the default `false` — which is what the controller this was ported from
> does — a code keeps working until it expires, *including after it has already
> logged someone in*. Anyone who saw it in the meantime, over a shoulder or in a
> lock-screen SMS preview, can log in behind the user for the rest of the
> window. `true` clears the code the moment it is spent: one code, one login.
> It ships `false` only so that adopting this module cannot silently change how
> an existing deployment behaves. The attempt counter and any lock are reset on
> success either way.

> **Wart, faithfully preserved.** `login-otp` validates inside its own
> catch-all, so a wrong-length code answers **500 with the generic failure
> message**, not Laravel's 422 field error. That is what the front end this was
> ported from reads in production today. If you are adopting fresh and do not
> need that, override `otp.messages.login_failed` — or fix it upstream and
> retest both sides together.

### Staff impersonation

Issue a short-lived token for a client's own account and redirect into the
portal holding it.

```php
'impersonation' => [
    'enabled' => true,
    'permission' => 'Impersonate Client',
    'target_column' => 'company_contact_id',
    'expires_minutes' => 60,
    'log_model' => \App\Models\ImpersonationLog::class, // or false to log nothing
],
```

- `POST /ajax/impersonateClient` `{id}` → `{url}` (session + permission gated)
- `POST /api/validateImpersonationToken` `{token}` → the whitelisted user payload

The redirect URL is built from `config('portal.url')` (override with
`impersonation.portal_url`), guarding against a doubled `/portal` segment.

The security shape is the point:

- only tokens named `impersonation-token%` are revoked when a new one is issued —
  the client's own login tokens survive, or staff opening an account would sign
  the client out of their portal;
- the validate endpoint verifies the plaintext against the stored hash
  (`PersonalAccessToken::findToken`) rather than trusting an id, and rejects any
  token that is not an impersonation token, so a stolen portal token cannot be
  laundered into a session through it;
- it answers with a **whitelisted** payload only. It is unauthenticated and its
  token travels in a URL; serializing the model would hand whoever holds that URL
  the client's live OTP hash and portal data.

The acting staff id is encoded in the token name, because `Auth::user()` during
an impersonated request is the *client*:

```php
use Visnsstudio\VisnsPackages\Support\ImpersonationActor;

ImpersonationActor::id();              // the real human, or null
ImpersonationActor::isImpersonating(); // bool
```

Publish and run the audit-log migration
(`vendor:publish --tag=visns-packages-migrations`), or point `log_model` at your
own class. The migration no-ops if the table already exists.

### Zoom Phone call queue pop

Receives Zoom Phone events, keeps a table of what is ringing right now, and
broadcasts it to every monitoring browser.

```php
'call_queue' => [
    'enabled' => true,
    'webhook_secret_token' => env('ZOOM_WEBHOOK_SECRET_TOKEN'),
    'append_env_suffix' => true,     // dev and prod sharing one Pusher app
    'caller_enrichment' => \App\Helpers\CallerClientPreview::class,
    'api' => [/* ZOOM_ACCOUNT_ID, ZOOM_CLIENT_ID, ZOOM_CLIENT_SECRET */],
],
```

| Method | URI | Guard |
| --- | --- | --- |
| POST | `/api/zoom/webhook` | signature only |
| GET | `/ajax/call-queue/live` | `permission:Call Queue Monitor` |
| GET | `/ajax/call-queue/settings` | `permission:Call Queue Settings` |
| PUT | `/ajax/call-queue/settings/{queueId}` | `permission:Call Queue Settings` |

Broadcasts `CallQueueRinging` / `Answered` / `Ended` as `ShouldBroadcastNow` on
the private channel `call_queue.channel` (default `call-queue-monitor`). Set
`append_env_suffix` when environments share one Pusher app, or dev broadcasts
land in production browsers. The package authorizes the channel itself against
the monitor permission; set `register_broadcast_channel => false` to do it
yourself in `routes/channels.php`. The front end should read the channel name
from `/ajax/call-queue/live` rather than hardcoding it.

`GET /ajax/call-queue/live` answers with what is ringing right now plus the
settings the pop needs to behave like the server:

| Key | What it is |
| --- | --- |
| `calls` | The live calls, each in the same shape the `ringing` broadcast carries |
| `pickup_codes` | Dial strings keyed by `pickup_key` (a queue id, or `direct`) |
| `channel` | The Echo channel to subscribe to — never hardcode it |
| `missed_grace_ms` | `missed_grace_seconds` in milliseconds |
| `max_ringing_ms` | `max_ringing_seconds` in milliseconds |

The last two are published because the browser ages cards out too, and a pop
that disagrees with the server about when a call stopped being live is the
flicker the leg bookkeeping exists to avoid. They are configuration, so the
component reads them rather than carrying numbers of its own.

**Dispatching your own event classes.** An application that already has
`App\Events\CallQueue*` — with listeners and tests written against them — cannot
be reached by dispatching the package's classes. Laravel's `Event::fake()` and
its listener registry key on the **exact** class name, so a subclass, a
`class_alias()` or a container binding is a different key and simply never
matches. Name your classes instead:

```php
'call_queue' => ['events' => [
    'ringing'  => \App\Events\CallQueueRinging::class,
    'answered' => \App\Events\CallQueueAnswered::class,
    'ended'    => \App\Events\CallQueueEnded::class,
]],
```

**Required constructor contract** — a replacement is constructed with exactly the
arguments the package class it replaces takes:

| Key | Constructor |
| --- | --- |
| `ringing` | `__construct(ZoomLiveQueueCall $call)` |
| `answered` | `__construct(string $callId)` |
| `ended` | `__construct(string $callId)` |

> The model handed to `ringing` is
> **`Visnsstudio\VisnsPackages\Models\ZoomLiveQueueCall`**, not your application's
> own model of the same name. If your event type-hints `App\Models\ZoomLiveQueueCall`
> the call is a `TypeError` — widen the hint to the package model, or drop it.
> This is the one edit adopting the module requires in an existing event class.

Each key is independent; anything left unset keeps the package's own event. A
class name that does not load falls back to the package event and logs a warning
— a typo in config should cost the pop its custom listener, not stop the webhook
recording calls at all.

Behaviour worth knowing before you point Zoom at it:

- The webhook answers **200 to everything** bar a bad signature. Zoom retries and
  eventually *disables* endpoints that error or answer slowly.
- An unset `webhook_secret_token` rejects every delivery. The endpoint is inert
  rather than open while the Zoom app does not exist yet.
- Zoom's queue events arrive in two shapes — sometimes the callee *is* the queue,
  sometimes the queue only appears under `forwarded_by`. Both match.
- **Zoom's events are per LEG, not per call.** One `call_id` rings every queue
  member, and each member's extension rings a desk phone *and* the Zoom app — so
  a single call produces several `phone.callee_ringing`, several
  `phone.callee_missed` and several `phone.callee_ended`. Treating any one of
  them as "the call is over" closes the pop on every screen while the other
  handsets ring on, which is exactly what used to happen (on one production call
  it beat the answer by a moment). The live-call row therefore keeps a `legs`
  map, and the rule is the office's own: *if it stops ringing, it should close
  for everyone.* The card closes the instant the number of legs still ringing
  reaches zero, and not before.
  - `phone.caller_ended` is the caller ringing off — the whole call is over, so
    it closes regardless of legs. `phone.callee_answered` closes it too.
  - `missed_grace_seconds` (default **20**) is how long a leg that timed out or
    was declined keeps its card up. Zoom's queue overflow re-offers the same
    `call_id` a second later, and a card that blinks off and back on is worse
    than one that lingers.
  - `max_ringing_seconds` (default **120**) is the safety net for the other
    direction: a closing event Zoom never delivered. A row nothing has rung in
    that long stops being live and is pruned on the next snapshot read, rather
    than sitting there as a phantom pop until the far longer
    `stale_after_minutes` sweep notices.
  - A row written before this existed has no legs recorded, and still closes on
    the first `phone.callee_ended` it sees — "we do not know" must not mean
    "keep the card up".
- Caller enrichment runs once, on the webhook thread, not in each watching
  browser. Implement `Visnsstudio\VisnsPackages\Contracts\CallerEnrichment`; a
  hook that throws costs the pop its client block, never the pop.
- Per-queue pickup codes and pop exclusions live in `zoom_call_queue_settings`,
  read through a 60-second cache that is busted on save. Codes are stored bare;
  Zoom fixes a `*99` prefix, so `8781` is dialled `*998781`.
- **Zoom's ringing payload names a queue and does not identify it** (4.15.3).
  Verified on production: `forwarded_by` on a queue-distributed leg carries
  `{name, extension_type: "callQueue", extension_number}` and **no `id` and no
  `extension_id`** — so the pickup code could not be looked up and the card drew
  no Pick up button, and an excluded queue popped anyway. The settings row now
  stores the queue's `extension_number` (written by the settings page from Zoom's
  own listing, the one place the id and the number are in our hands together), and
  `resolveQueue()` turns a nameless node back into an id through
  `ZoomCallQueueSetting::idsByExtensionAndName()` — extension number first
  (exact), then name (case-insensitive), behind a ten-minute cache
  (`call_queue.queue_id_cache_ttl`) and **no Zoom API call on the webhook path**.
  A node matching neither keeps the old behaviour: named, popped, no pickup key.

> **Zoom API limit, proven and documented.** Saving a pickup code pushes the
> policy to Zoom first and only stores the code if Zoom took it — but Zoom
> applies the *enable* half and silently drops the digits. The digits still have
> to be typed into the Zoom admin UI; this package's table is the source of truth
> for what the pop dials. The payload carries the code anyway, so the day Zoom
> honours it this starts working with no code change. The full write-up is in
> `src/Services/Zoom/ZoomCallQueueService.php` — read it before re-investigating.

**Substituting your own Zoom client.** The settings page's client is named in
config and resolved through the container:

```php
'call_queue' => [
    'zoom_service' => \App\Helpers\ZoomCallQueueService::class,
],
```

A class **string**, never a closure, so the file survives `config:cache`. Because
the container is asked for whatever class is named, an `instance()` or `bind()`
double for *that* class is honoured — which is how a test suite guarantees no
save reaches the live Zoom tenant:

```php
$this->app->instance(\App\Helpers\ZoomCallQueueService::class, $fake);
```

Required public contract. Your class need not extend anything here — it only has
to answer these:

| Method | Called by | Must return |
| --- | --- | --- |
| `listQueues(): array` | settings page load | `['success' => bool, 'queues' => array<int, array>, 'error' => string?]` — each queue keyed `id`, `name`, `extension_number`, `status`, `phone_numbers[0].number` |
| `setPickupCode(string $queueId, string $code): array` | saving a code | `['success' => bool, 'http_code' => int?, 'error' => string?]`; `$code` is bare digits, no `*` |
| `disablePickupCode(string $queueId): array` | clearing a code | same shape as above |
| `getQueue(string $queueId): array` | — | not called by this package; present on its own client |
| `getPolicies(string $queueId): array` | — | not called by this package; present on its own client |

Only the first three are on the request path. `success => false` on either write
returns 422 with your `error` as the message and stores nothing, so the pop can
never advertise a code your client refused. A `zoom_service` naming a class that
does not load falls back to the package's own client rather than 500-ing the
settings page.

The `call_queue.api.*` credentials are read by the **package's** client only; a
replacement is built by the container and reads its own configuration.

Two tables are needed; publish and run the migrations
(`vendor:publish --tag=visns-packages-migrations`). Both no-op if the table
already exists, so an application that already has them can adopt the module
without a clash.

#### Zoom Phone presence — the live extension roster

An opt-in extension of this module (`call_queue.presence.enabled`): "who is on
the phone right now", served at `ajax/call-queue/presence` and drawn by
`ZoomPhoneBadge` in visns-components, mounted as a header chip through
`Navigation`'s `renderers` slot.

It answers with two sources joined, because Zoom offers no single one:

| | Source | Why |
| --- | --- | --- |
| **Who** | `GET /phone/users`, cached `roster_cache_ttl` seconds | Only the REST API knows about an extension that has not had a call today. A directory built from webhooks alone starts empty and never lists the quiet half of the office. |
| **What** | The signed webhook this module already receives | Zoom Phone has no "is this extension busy" endpoint. `/users/{id}/presence_status` is Zoom **Meetings** presence — available / in a meeting / DND — which says nothing about calls, and needs a scope a Phone-only app does not carry. |

The browser never talks to Zoom: it reads this endpoint, then listens on the
call queue's own broadcast channel for `.phone.presence` while it is open.
Sharing the channel is deliberate — the two surfaces show the same class of
information to the same people, so a second private channel would only mean a
second `/broadcasting/auth` round trip and a second registration to keep in
step. `presence.permission` defaults to `permissions.monitor` for the same
reason.

`PhonePresenceRecorder` writes one row per **leg** into `zoom_phone_live_calls`,
keyed `call_id|extension`: Zoom reuses one `call_id` across every handset a
queue call is fanned out to, so the call id alone would let five ringing phones
overwrite each other into one row. A row is created when a leg starts ringing
and lives until the call ends — unlike `zoom_live_queue_calls`, whose rows die
on pickup because the pop is finished with them. Anything Zoom never closed is
pruned on read (`stale_after_minutes`, `ringing_stale_after_minutes`).

Client names come from the same `caller_enrichment` hook the pop uses, so
number → client is resolved in exactly one place.

Events the marketplace app must subscribe to, **beyond** the pop's:
`phone.caller_ringing` and `phone.caller_connected` (the outbound legs). Without
them the roster shows inbound calls only.

Worth being explicit about: "Available" means *no live call leg for this
extension*, which is only as true as the webhook subscription is healthy. The
popover therefore always prints the age of its snapshot — or `Live`, once a
channel has actually reported `pusher:subscription_succeeded` — rather than
letting a row of green dots stand on its own.

One extra table (`2026_08_27_090000_create_zoom_phone_live_calls_table.php`),
idempotent like the other two.

### Vault (staff password manager)

Added in 4.4.0. A shared credential store for staff: title, username, URL, an
encrypted password, an encrypted TOTP seed and encrypted notes, with an access
log recording who read what.

> **Threat model, stated plainly.** Anyone with `APP_KEY` plus a database dump
> can read the vault. The three secret columns are encrypted with the application
> key, which means the key *is* the protection — keep it out of the repository,
> keep it out of anything that ships to a browser, and rotate it via
> `APP_PREVIOUS_KEYS` + `php artisan vault:reencrypt`. This module raises the bar
> against a stolen database; it does not defend against a compromised
> application server.

```php
'vault' => [
    'enabled' => true,
    'uris' => ['base' => 'ajax/vault'],
    'routes_middleware' => ['web', 'auth'],
    'permissions' => ['access' => 'Vault Access', 'manage' => 'Vault Manage'],
    'require_password_confirmation' => true,   // false: a live session is enough to reveal
    'confirmation_ttl_minutes' => 10,
    'throttle' => ['reveal' => '60,1', 'confirm' => '5,1'],
    'tables' => [
        'entries' => 'vault_entries',
        'access_logs' => 'vault_access_logs',
        'shares' => 'vault_shares',
    ],
    'user_model' => null,           // null = the package-wide user_model
    'search_columns' => ['title', 'username', 'url'],

    // External share links — see "Share links" below.
    'share' => [
        'enabled' => true,
        'uris' => ['public' => 'vault/share'],
        'routes_middleware' => ['web'],           // NO auth; that is the feature
        'throttle' => ['view' => '30,1', 'reveal' => '10,1', 'create' => '20,1'],
        'max_days' => 30,
        'view' => 'visns-packages::vault.share',
    ],
],
```

Then publish and run the migrations — the module needs `vault_entries`,
`vault_access_logs` and `vault_shares`:

```bash
php artisan vendor:publish --tag=visns-packages-migrations
php artisan migrate
```

**Permissions are not seeded here.** The application owns its permission table,
so create the two names in your own seeder:

| Permission | Grants |
| --- | --- |
| `Vault Access` | Use the vault at all: list, open, create private entries, reveal and copy. |
| `Vault Manage` | The administrative grant: create and edit **shared** entries, edit or delete anybody's entry, restore, and read the access log. |

Setting either name to `null` in config removes that gate — which for `manage`
means every user with access is treated as an administrator, so do it only if
something else is enforcing it.

#### Endpoints

All relative to `vault.uris.base` (default `ajax/vault`); all carry
`permission:Vault Access` on top of `routes_middleware`.

| Method | URI | Extra guard | What it does |
| --- | --- | --- | --- |
| GET | `{base}` | — | Paginated list. `search`, `page`, `per_page` (≤100), `sort` (`title`\|`username`\|`updated_at`), `direction`, `include_deleted` (manage only). |
| POST | `{base}` | manage, for a **shared** entry | Create. 201 with the detail payload. |
| GET | `{base}/{id}` | — | Detail, including decrypted `notes`. Logs `view`. |
| PUT | `{base}/{id}` | owner or manage; manage for anything **shared** | Update. |
| DELETE | `{base}/{id}` | owner or manage | Soft delete. 204. |
| POST | `{base}/{id}/restore` | manage | Undelete. 200 detail payload. |
| POST | `{base}/confirm-password` | `throttle:5,1` | Re-check the caller's own password. 204, or 422 + a `confirm_failed` log row. |
| POST | `{base}/{id}/reveal` | `vault.confirmed`, `throttle:60,1` | `{ "password": ... }`, `Cache-Control: no-store`. Logs `reveal_password`. |
| GET | `{base}/{id}/otp` | `throttle:60,1` | `{ code, expires_in, period }`, `no-store`. 404 with no seed. Logs `otp`. |
| POST | `{base}/{id}/log` | — | Body `{ "action": "copy_username" }`. 204. |
| GET | `{base}/{id}/log` | manage | That entry's access log, newest first. |
| GET | `{base}/log` | manage | The whole log; filters `user_id`, `action`. |


#### Things a front end has to know

- **No list or detail payload ever contains a password or a TOTP seed.** They are
  absent, not null. `has_totp` tells you whether the OTP endpoint will answer.
- **Reveal answers 423, not 401 or 403**, when the password confirmation has
  lapsed: `{ message, reason: "password_confirmation_required", ttl_minutes }`.
  Match on `reason`, not the message. A 401 would send most SPA interceptors into
  a logout that is not wanted here.
- **An entry you cannot see is a 404**, never a 403 — including on PUT and
  DELETE. A 403 would answer "does an entry with this id exist" for anyone who
  cared to ask.
- **`password` and `totp_secret` are three-state on PUT**: key **absent** leaves
  the stored secret alone, **null or empty** clears it, a **value** replaces it.
  A form that (correctly) never received the current password must omit the key,
  not send an empty string. Every other field is an ordinary partial update, bar
  `title`, which is required.
- `password_rotated_at` moves only when the password itself changes — not on a
  rename, and not on `vault:reencrypt`.
- `expires_in` counts down to the TOTP period boundary, not a full period. Re-ask
  for a code when it hits zero.

#### TOTP seeds

Paste the whole `otpauth://totp/...` URI, not just the secret: it is the only
form that carries `digits`, `period` and `algorithm`, and an 8-digit or
60-second entry stored without them generates confidently wrong codes forever. A
bare base32 secret is accepted too and takes the defaults (6 digits, 30 seconds,
SHA-1). Secrets are proved by generating a code before anything is stored, so a
bad seed is a 422 at save time rather than a failed login weeks later.

#### Rotating the application key

```bash
# 1. New key in APP_KEY, old key still in APP_PREVIOUS_KEYS.
# 2. While the old key is still listed:
php artisan vault:reencrypt
# 3. Only now remove the old key from APP_PREVIOUS_KEYS.
```

Order matters and the command cannot check it: remove the old key first and the
rows are unreadable to everybody. The rewrite goes through the query builder with
values encrypted by hand — Eloquent's dirty check considers an encrypted
attribute unchanged when it decrypts to the same plaintext, which is exactly the
case a rotation has to write — and it deliberately leaves `updated_at` alone.

```bash
php artisan vault:prune-log --days=365   # trim the access log; schedule it
```

#### Tidying imported titles

Importers commonly build a title that is unique across the whole practice by
prefixing the client — `"Karrinyup Dental Centre — MiVBS"`. Once the entry is
also *linked* to that client, the list shows the name twice and the part that
distinguishes one credential from another is pushed off the end of the column.

```bash
php artisan vault:strip-client-titles --dry-run    # a before → after table
php artisan vault:strip-client-titles [--force]    # confirms unless forced
```

Strips the client name plus an em dash, en dash or hyphen from the **front** of
a title, case-insensitively, using the stored `client_label` and — where
`vault.client.model` is configured — the live client name too, preferring the
longer match. A title that merely *starts with* the client's name without a
separator is left alone, and a row whose remainder would be empty is skipped: an
entry with no title is worse than one with a redundant one. Writes go through
`save()`, so an application that has subclassed `VaultEntry` for auditing gets
its audit rows.

#### Share links

Added in 4.8.0. Send one credential to somebody who has no account:
`POST {base}/{id}/shares` mints a URL at `/vault/share/{token}` (48 hex
characters from `random_bytes(24)`), the recipient opens it, presses **Reveal**,
and gets the fields the link was created with.

> **THE LINK IS THE CREDENTIAL.** There is no password on the far side. Anyone
> holding the URL, inside its expiry and its view budget, reads what it carries.
> Say so to your users; the front end in `visns-components` does.

| Method | URI | Guard | What it does |
| --- | --- | --- | --- |
| GET | `{base}/{id}/shares` | `Vault Access` | Every link for the entry, closed ones included. Never a token or a hash. |
| POST | `{base}/{id}/shares` | `Vault Access`, `throttle:20,1` | Body `{ fields: [...], expires_in_hours, max_views? }`. **201 with `url` — the only time it exists.** Logs `share_create`. |
| DELETE | `{base}/{id}/shares/{share}` | creator or `Vault Manage` | Revoke. Idempotent. Logs `share_revoke`. |
| GET | `/vault/share/{token}` | none, `throttle:30,1` | The neutral page. **No secret in the body and no view spent.** |
| POST | `/vault/share/{token}` | none, `throttle:10,1` | Reveal. Spends one view, `no-store`. Logs `share_view`. |

`fields` is any of `username`, `password`, `totp`, `url`, `notes`. An expiry is
required and capped at `share.max_days`; there is no "never" at any layer.

Six things are load bearing:

- **Only the SHA-256 of the token is stored.** The create response is the one
  and only copy of the URL — it cannot be looked up again, by anyone, including
  you. A database dump yields no working links.
- **The GET renders nothing sensitive and spends no view.** Slack, Teams,
  WhatsApp and most mail scanners fetch a URL the moment it is pasted; a secret
  in the GET body would land in a preview cache and burn a one-view link before
  the recipient ever clicked. The reveal is a `POST` from a real button, and a
  bot does not press buttons.
- **Values are read LIVE at reveal time, never snapshotted.** Revoking, rotating
  the password or soft-deleting the entry all take effect on the next reveal,
  and there is exactly one copy of each secret in the database. The cost: a
  rotation between sending the link and it being opened silently changes what
  the recipient receives.
- **`totp` shares the current six-digit code**, computed server-side at reveal.
  The seed is never shareable — a permanent second factor in the same message as
  the password is not a second factor.
- **Unknown, expired, revoked and spent all return the identical 404 page**, so
  a dead link is not an oracle for which.
- **A view is spent by one guarded `UPDATE`**, never read-then-write, so two
  simultaneous clicks on a one-view link cannot both succeed.

The public page is a self-contained Blade view — no bundle, no session beyond
the CSRF token, no external asset — carrying `X-Robots-Tag: noindex`,
`Referrer-Policy: no-referrer` and `Cache-Control: no-store`. Publish
`visns-packages-views` and repoint `share.view` to restyle it.

A `share_view` log row carries the **reader's** IP and user agent against the CRM
account that **created** the link; the reader has no account, and inventing one
would be worse than attributing the access to whoever is genuinely accountable.

Set `share.enabled` to `false` to remove the endpoints and the public route
entirely. Existing rows are left untouched and unreachable.

#### Auditing

This package does not depend on `owen-it/laravel-auditing`, so `VaultEntry`
implements no auditing contract. An application that audits everything else it
owns should subclass it, add the `Auditable` interface and trait, and set
`$auditExclude = ['password', 'totp_secret', 'notes']` — the audit table is not
encrypted, and an unexcluded change event writes the old and new secret into it
in the clear.

### Messaging (SMS)

Added in 4.5.0. A virtual SMS inbox and outbox for staff, hanging off the
practice's own phone numbers ("lines"): threads, per-user unread counts, canned
templates, a live push when a text arrives, and manual client linking for the
numbers the CRM does not recognise.

> **The transport is pluggable, and that is the point.** This module was built
> before the provider was available — the practice is waiting on an SMS-capable
> mobile number for its Zoom Phone account. So it ships **fully usable today**
> with a dev transport, **inert and safe** in production with the null
> transport, and **ready for Zoom** the day the number exists: one config key.

> **Nothing here ever deletes a message.** SMS to and from clients is a client
> communication under an AFSL record-keeping obligation. `sms:prune` archives
> quiet threads; deleting a line is a soft delete and its history stays. If your
> retention policy requires destruction, that is a deliberate act you write
> yourself — this module will not do it for you by accident.

```php
'messaging' => [
    'enabled' => true,
    'uris' => ['base' => 'ajax/sms'],
    'routes_middleware' => ['web', 'auth'],
    'permissions' => ['access' => 'Messaging Access', 'manage' => 'Messaging Manage'],
    'tables' => [
        'lines' => 'sms_lines',
        'line_user' => 'sms_line_user',
        'threads' => 'sms_threads',
        'messages' => 'sms_messages',
        'thread_reads' => 'sms_thread_reads',
        'templates' => 'sms_templates',
        'system_messages' => 'sms_system_messages',
        'campaigns' => 'sms_campaigns',
        'campaign_recipients' => 'sms_campaign_recipients',
        'opt_outs' => 'sms_opt_outs',
    ],
    'transport' => 'null',          // 'zoom' | 'log' | 'null' | a class-string
    'default_country' => 'AU',      // 04xx -> +614xx
    'system_line' => null,          // E.164 of the line codes/OTPs go out on
    'channel' => 'sms-line',        // private "sms-line.{lineId}"
    'append_env_suffix' => false,
    'register_broadcast_channel' => false,
    'events' => [
        'received' => \Visnsstudio\VisnsPackages\Events\SmsReceived::class,
        'updated' => \Visnsstudio\VisnsPackages\Events\SmsMessageUpdated::class,
    ],
    'client_resolver' => null,      // (string $e164) => ['id'=>..,'name'=>..]|null
    'client_search' => null,        // (string $q) => [['id'=>..,'name'=>..,'numbers'=>[...]]]
    'client_details' => null,       // (int|string $clientId) => ['first_name'=>..,'next_event'=>..]|null
    'page_size' => 50,
    'max_body_length' => 1600,
    'zoom' => ['api' => null, 'send_path' => '/phone/sms/messages'],
    'user_model' => null,

    // See "Bulk campaigns and opt-outs" below. `opt_out` is always live;
    // `bulk` ships disabled and registers no routes until it is turned on.
    'opt_out' => [...],
    'bulk' => ['enabled' => false, ...],
],
```

Then publish and run the migrations — the module needs ten tables:

```bash
php artisan vendor:publish --tag=visns-packages-migrations
php artisan migrate
```

**Naming.** Everything is prefixed `sms_` / `Sms` on purpose. Consuming
applications already have a `Message` model, a `messages` table and a `/messages`
route of their own; a module that collided with those would be unadoptable.

**Permissions are not seeded here.** The application owns its permission table,
so create the two names in your own seeder:

| Permission | Grants |
| --- | --- |
| `Messaging Access` | Use messaging at all: the lines you are attached to, their threads, sending, reading, archiving, templates. |
| `Messaging Manage` | The administrative grant: **every** line whether attached or not, line settings and the staff pivot, template writes, and the inbound simulator. |

Setting either name to `null` removes that gate — which for `manage` means every
user with access administers, so do it only if something else is enforcing it.

#### Visibility, in one sentence

A user sees a line when they are attached to it in `sms_line_user`, or when they
hold `Messaging Manage` — and a line you cannot see does not exist: its threads,
messages and unread counts all 404 rather than 403, because a 403 on a thread id
would answer *"is this client texting the practice"* for anyone who cared to
enumerate.

#### Transports, and how to switch to Zoom

| `transport` | What a send does | Where it belongs |
| --- | --- | --- |
| `'null'` | Nothing leaves. The message is stored with status `not_connected` and shown greyed out in the thread, so the practice can see what it *tried* to send. | Production, until the SMS-capable number exists. **The default.** |
| `'log'` | Writes the SMS to the log, reports `sent`, and **texts back** — an inbound auto-reply lands on the same thread a second or two later. Exercises unread counts, broadcasts, ordering and read marks with no Zoom account, no tunnel and no phone. | Development only. `sent` here means "written to `storage/logs`". |
| `'zoom'` | The real thing: `POST /phone/sms/messages`. | Once the number is live. |
| a class-string | Your own `Visnsstudio\VisnsPackages\Contracts\SmsTransport`, built through the container. | Another provider. |

To go live with Zoom:

1. Set `'transport' => 'zoom'`.
2. In the Zoom marketplace app, add the three event subscriptions
   `phone.sms_received`, `phone.sms_sent`, `phone.sms_sent_failed` **to the
   existing webhook URL** — Zoom subscribes one URL per app, so SMS events arrive
   on the call queue's endpoint already carrying its signature. Nothing else
   about the webhook changes.
3. Grant the app the SMS scopes. At time of writing these are `phone:read:sms`
   and `phone:write:sms`, or their granular equivalents
   (`phone:read:list_sms_sessions:admin`, `phone:write:sms_message:admin`) —
   **confirm these against the current Zoom scope list**, which has been
   reorganised more than once.
4. `php artisan sms:sync-lines` to stamp each line with the Zoom user that
   actually holds its number.
5. Connect the **user-level** SMS app — see
   [Sending needs a SECOND Zoom app](#sending-needs-a-second-zoom-app-user-level)
   below. Without it, only the account owner's own number can send.

> **What has and has not been proved.** The Zoom transport is written against
> Zoom's published "Send SMS" and `phone.sms_*` references and has **never been
> run against a live SMS-enabled account**. The request body lives alone in
> `Services\Zoom\ZoomSmsClient::sendBody()` with a docblock saying so, and every
> field of every webhook payload is read defensively with `raw_payload` kept
> verbatim. When the live account confirms the field names, that method and the
> test that pins its shape are what change.

By default the messaging module reuses the call queue's `call_queue.api`
credentials, which is right whenever both features live in the same Zoom
Server-to-Server app. Set `messaging.zoom.api` (same keys) only when they do not.

#### Sending needs a SECOND Zoom app, user-level

> **Proved on the live tenant.** A Server-to-Server token can send **only from
> the account owner's own number.** Zoom checks `POST /phone/sms/messages`
> against the *identity* of the token — the token's user must **be**
> `sender.user_id` — and an S2S token acts as the account owner. Every send
> from a shared line comes back
>
> ```json
> { "code": 7639, "message": "You do not have permission to send SMS for this user" }
> ```
>
> while the same code sending from the owner's number answers 201. No
> account-level scope lifts it. The fix is a **User-managed OAuth app**,
> authorised once while signed in to Zoom as the user who holds the line's
> number.

So the module reads a second credential, and only for the send:

| Call | Token |
| --- | --- |
| `POST /phone/sms/messages` | the `zoom_sms` **user** connection, when one exists |
| `GET /phone/users` (`sms:sync-lines`, the settings page), call queues, webhooks | the Server-to-Server app, always |

With no `zoom_sms` connection, sending behaves exactly as it did before this
existed — the same curl path on the same account token. Nothing to switch on.

Set it up as an [`oauth2` integration](#integrations) called **`zoom_sms`**
(`ZoomSmsClient::USER_PROVIDER`), then in the Zoom Marketplace:

1. **Develop → Build App → General App**, and set **"Intent to publish"** to
   **No** — this app is for one account and publishing it would put it through
   review for nothing.
2. Under **Basic Information → App Credentials**, note the **Client ID** and
   **Client Secret**, and add the **OAuth Redirect URL**
   `<app-url>/integrations/oauth/zoom_sms/callback`. Zoom matches it character
   for character, scheme and trailing slash included. Add the same value to
   **OAuth allow lists**.
3. **Scopes** — user-level, no `:admin` suffix (an admin scope puts the token
   back on the account and reintroduces 7639):
   `phone:write:sms`, `phone:read:sms_message`, `user:read:user`. Zoom has
   reorganised its Phone scopes more than once and not every account is offered
   the same list; if the consent screen answers `4700 Invalid scope`, trim the
   list to what the app actually shows — the integration's `scopes` field
   overrides the config without a deploy.
4. **Activate** the app (a Development-only app still issues tokens for the
   account that built it).
5. In the CRM: **Settings → Integrations → Zoom SMS**, paste the client ID and
   secret, save, then **sign in to Zoom as the user who holds the line's number**
   and press **Connect**. Press **Test connection** afterwards — the probe reads
   `GET /users/me` and reports *which* account is connected, which is the one
   thing nothing else in the UI would ever tell you.

Two behaviours worth knowing:

- **The refresh token rotates on every refresh** and the old one dies
  immediately, so both tokens are re-persisted each time
  (`OAuthConnection::updateTokens()`). A refresh that cannot be stored is a
  locked-out integration, not a slow one.
- **A mismatched sender is substituted, not refused.** If `SmsLine::zoom_user_id`
  is not the token's own user, the send goes out with the *token's* id and logs
  `sms.zoom sender substituted with the connected Zoom user` — that is the only
  id Zoom will accept from this token, and a message from a slightly unexpected
  number beats no message. The log line and the probe are how you find out.

#### Endpoints

All relative to `messaging.uris.base` (default `ajax/sms`); all carry
`permission:Messaging Access` on top of `routes_middleware`. "manage" in the
guard column is checked inside the controller and answers 403, so a user without
it keeps a working inbox.

| Method | URI | Guard | What it does |
| --- | --- | --- | --- |
| GET | `{base}/status` | — | `{transport, connected, lines_count, unread_total}`. `connected` is true only under the Zoom transport. |
| GET | `{base}/lines` | — | `{data: [{id, label, phone_number, display_number, active, unread_count}]}` — the lines this user may work. |
| GET | `{base}/unread` | — | `{total, by_line: {}, by_thread: {}}`. Deliberately cheap: one grouped query. Poll it every 30s as a backstop to the broadcast. |
| GET | `{base}/threads` | — | Paginated. `line_id`, `client_id`, `search`, `unread_only`, `archived`, `page`, `per_page` (≤100). Ordered by `last_message_at` desc. |
| POST | `{base}/threads` | — | `{line_id, to, body?}` → find-or-create the thread for the normalised `to`, optionally send `body`. 201 `{thread, message\|null}`. 422 on a number that cannot be read. |
| GET | `{base}/threads/{id}` | — | `{thread, messages[], has_more}`, oldest→newest. `before=<message id>`, `limit` (≤200). **Marks the thread read for this user.** `thread.client` is enriched by `client_details` here and nowhere else. |
| POST | `{base}/threads/{id}/messages` | — | `{body}` (≤ `max_body_length`) → 201 `{message, thread}`. Sends synchronously and reports the real status. |
| POST | `{base}/threads/{id}/read` | — | 204. |
| POST | `{base}/threads/{id}/archive` · `/unarchive` | — | 204. |
| PUT | `{base}/threads/{id}` | — | `{client_id?, client_name?, contact_name?}` → link, unlink or label. |
| GET | `{base}/clients/search?q=` | — | Proxies `client_search`. `{data: []}` when unset. |
| GET | `{base}/templates` | — | Active templates in `sort` order. `include_inactive=1` for administrators. |
| POST · PUT · DELETE | `{base}/templates[/{id}]` | manage | `{id, name, body, active, sort}`. DELETE is a soft delete. |
| GET | `{base}/settings/lines` | manage | Every line incl. `deleted`, its `users[]`, `zoom_connected`, and `zoom_users[]` when Zoom answers. |
| POST · PUT · DELETE | `{base}/settings/lines[/{id}]` | manage | `{label, phone_number, zoom_user_id?, zoom_user_email?, active?, user_ids[]}`. Number is normalised to E.164 and unique. |
| POST | `{base}/threads/{id}/simulate-inbound` | manage, non-Zoom transports only | `{body}` → records an inbound message as if from the external number. **422 while Zoom is connected.** |

`client_id` is what a client page's "SMS" tab is built on: the same list, every
line the user can work, narrowed to the conversations linked to that client
record. It filters **on top of** line visibility rather than around it — a
conversation with the same client on a line the user is not attached to stays
invisible — and it applies to the `unread_only` view as well. An id nothing is
linked to lists nothing.

The webhook is **not** registered by this module — see the Zoom step above.

#### Events and the broadcast channel

Two events, both `ShouldBroadcastNow`, both on the **line's own** private channel
`sms-line.{lineId}` (plus `.{env}` when `append_env_suffix` is true — which any
deployment sharing one Pusher app between environments needs).

| Event | `broadcastAs` | When |
| --- | --- | --- |
| `Events\SmsReceived` | `sms.received` | An inbound text arrived. |
| `Events\SmsMessageUpdated` | `sms.updated` | A message was sent from here, confirmed, or failed. |

Both carry the same payload:

```json
{
  "thread":  { "id": 12, "line_id": 3, "external_number": "+61412345678",
               "display_number": "0412 345 678",
               "client": { "id": 7, "name": "Cleo Client" }, "contact_name": null,
               "last_message": { "body": "...", "direction": "in",
                                 "status": "received", "at": "..." },
               "unread_count": null, "archived_at": null, "updated_at": "..." },
  "message": { "id": 88, "thread_id": 12, "direction": "in", "body": "...",
               "status": "received", "error": null, "user": null,
               "attachments": [], "created_at": "...", "sent_at": null,
               "delivered_at": null, "received_at": "..." }
}
```

`unread_count` is **null on a broadcast** and only that. It is a per-user number
and a broadcast goes to everybody on the line, so the front end recounts (it
knows whether the thread is open) or re-polls `{base}/unread`. Every HTTP payload
carries the real number.

Set `register_broadcast_channel => true` to have the package authorise the
channel — admitting the staff attached to that line plus anyone holding manage,
which is exactly the HTTP rule. Leave it false and authorise it yourself in
`routes/channels.php`.

The two event **classes** are configurable for the same reason the call queue's
are: `Event::fake()` keys listeners by exact class name, so an application whose
listeners are written against its own `App\Events\Sms*` classes can only be
reached by dispatching those. A replacement is constructed as
`__construct(SmsThread $thread, SmsMessage $message)` with the **package's**
models, so it must widen or drop those type hints.

#### Hooks the application provides

```php
'client_resolver' => \App\Helpers\CallerClientPreview::class,
'client_search'   => \App\Helpers\ClientNumberSearch::class,
```

`client_resolver` is deliberately the **same contract as the call queue's caller
enrichment** (`Contracts\CallerEnrichment`): one invokable, called with an E.164
number, returning `['id' => .., 'name' => .., ...]` or null. Pass the same
implementation to both and a number that pops a client card on an incoming call
also names the client on an incoming text. It is called once, when a thread is
first created — re-resolving per message would put an application query on the
webhook's hot path — and a throwing hook costs the thread its client name, never
the message.

`client_search` takes the typed term and returns
`[['id' => .., 'name' => .., 'numbers' => [['label' => 'Mobile', 'number' => '+61...']]]]`.
Unset means the composer simply has no search; the number box still works.

`client_details` is what makes a **template** worth having. It takes the thread's
stored `client_id` and returns the detail a placeholder needs:

```php
['first_name' => 'Cleo', 'last_name' => 'Client', 'name' => 'Client, Cleo (Ms)',
 'next_event' => ['title' => 'Annual review', 'date' => '2026-08-24T14:30:00+08:00']]
```

Every key is optional. The result is merged into the `client` block of
`GET {base}/threads/{id}` — **that one endpoint only**, never the inbox list,
because fifty rows would be fifty lookups for placeholders nobody is typing —
and the front end fills `{first_name}`, `{last_name}`, `{name}`, `{date}` and
`{time}` from it when a template is inserted. The thread's own `id` is never
overwritten and its `name` survives unless the hook returns a non-empty one, so
a conversation a human linked and labelled by hand keeps that label. A missing
or throwing hook costs the placeholders, never the conversation: an unfilled
token is left verbatim for the sender to type over.

#### Transactional SMS: login codes and OTPs

The same Zoom line can carry the application's **own** texts — a staff login's
second factor, a portal OTP — and those must **never** appear in the shared
inbox. A thread is readable by everyone attached to its line, so a code routed
through `SmsService::send()` would publish one person's second factor to their
colleagues.

`Services\Sms\SmsSystemSender` is the separate path:

```php
$result = app(SmsSystemSender::class)->send('0412 345 678', $message, 'two_factor');

$result->ok;                 // bool
$result->error;              // string|null - 'unusable number', 'SMS is not connected', ...
$result->providerMessageId;  // string|null
$result->record;             // SmsSystemMessage|null
```

No thread, no broadcast, no unread count — and **the body is never stored**.
There is no `body` column on `sms_system_messages` at all: what is kept is the
line, the purpose, the recipient, the status, the provider id and the time, which
is what an incident review needs and nothing that would let a reader of the
database use somebody's code. It never throws; the caller decides what a failure
means.

The line is `messaging.system_line` when set, else the first active line with a
`zoom_user_id` (Zoom refuses a send without one), else any active line —
`Services\Sms\SmsLineResolver`, shared with `sendToNumber()` so a code and a
reminder come from the same number.

`SmsWebhookHandler` recognises these on `phone.sms_sent` / `phone.sms_sent_failed`
by provider id **before** any other lookup, updates the row and returns — without
that guard it would thread the login code's own confirmation as "an outbound sent
from the Zoom app".

To use the line for staff two-factor, point the code channel's sender at it:

```php
'auth' => [
    'two_factor' => [
        'driver' => 'code',
        'sender' => \Visnsstudio\VisnsPackages\Auth\ZoomSmsTwoFactorCodeSender::class,
        'mobile_column' => 'mobile',   // where the user's number lives
    ],
],
```

It **throws** when there is no mobile on file or the send did not reach the
provider, which is the `TwoFactorCodeSender` contract: the login is refused
rather than allowed through with no code delivered.

For a client-facing message the application originates — an appointment
reminder — use `SmsService::sendToNumber($to, $body, $user = null, $line = null)`
instead. That one **does** thread it (the client can reply, and the reply has to
land somewhere a human will see) and returns null rather than throwing when there
is no line or the number cannot be read.

#### Numbers

Everything — a webhook payload, a typed number, a client record — is normalised
to E.164 by `Support\PhoneNumber` before it is stored or compared, because the
module's whole routing rule is an equality check between a stored line number and
a number the provider sent. `0412 345 678`, `+61 412 345 678`, `61412345678` and
`(08) 9375 2549` all canonicalise; `9375 2549` (a local number with no area code)
is **refused with a 422**, because texting the wrong person is worse than being
asked to retype it.

#### Commands

```bash
php artisan sms:simulate-inbound "+61893752549" "0412 345 678" "Running late"
php artisan sms:prune --days=180 [--dry-run]   # ARCHIVES threads; deletes nothing
php artisan sms:sync-lines [--dry-run]         # no-op unless transport is zoom
php artisan sms:send-campaigns [--budget=30]   # bulk; schedule it every minute
```

`sms:simulate-inbound` takes the line as an id or as its number and goes through
the same service a webhook does, so the thread, client match, unread count and
broadcast all behave identically. It refuses to run while the Zoom transport is
connected — on a live system it would write a message into a client's
conversation that the client never sent.

#### Bulk campaigns and opt-outs

Added in 4.15.0. Two pieces, and they are deliberately separate:

| | |
| --- | --- |
| **Opt-outs** | part of the messaging module itself. On whenever messaging is. |
| **Campaigns** | an opt-in sub-module, `messaging.bulk`, shipping **disabled**. |

##### Why opt-outs are not part of the campaign feature

Because the obligation is not part of the campaign feature either. The
Australian Spam Act 2003 requires a **functional unsubscribe facility** on a
commercial electronic message and requires it to be honoured — and **Zoom does
no STOP handling for Australian numbers**, so a client texting STOP to a Zoom
Phone line produces a webhook payload and nothing else. If this module did not
read it, nobody would. A practice that never sends a campaign still texts
clients, so the register, the keyword reading and the `/opt-outs` endpoints are
live whenever `messaging.enabled` is true.

```php
'opt_out' => [
    // Whole message, or its first word, case-insensitive after trimming punctuation.
    'keywords' => ['STOP', 'UNSUBSCRIBE', 'END', 'CANCEL', 'QUIT', 'OPT OUT', 'OPTOUT'],
    'opt_in_keywords' => ['START', 'UNSTOP', 'SUBSCRIBE'],
    // Sent back on the same thread when a keyword is recognised. Null = no confirmation.
    'reply' => 'You have been unsubscribed and will not receive further messages from this number. Reply START to opt back in.',
    'opt_in_reply' => 'You are subscribed again and may receive messages from this number.',
],
```

**The keyword rule is the whole message, or its first word** (or its first two,
for the two-word entries), after trimming and stripping surrounding punctuation,
case-insensitively:

| | |
| --- | --- |
| `STOP` · `stop.` · `stop please` · `opt out` | unsubscribed |
| `START` · `subscribe` | subscribed again |
| `Please stop sending these on a Sunday` | **nothing** |

That last row is the design. A sentence containing the word is a person talking
to the practice; unsubscribing them for it would be acting on a guess that
silently removes somebody from every future communication, and nobody would
notice for months.

Three consequences worth knowing:

- **The register is per NUMBER**, not per line and not per campaign. Somebody
  who types STOP means "stop texting me".
- **It stops BULK, and labels everything else.** Every thread payload carries
  `opted_out`, and the compose box should say so — but a staff member answering
  somebody who has written in is a conversation, and the endpoint does not refuse
  it.
- **The reading happens in `SmsService::recordInbound`**, which is the one place
  an inbound is written, so the simulator and the dev transport count too. It can
  never throw into the webhook: Zoom disables a subscription whose endpoint
  errors.

**An inbound message also un-archives its thread.** That behaviour lives here
rather than with campaigns because it is the other half of `archive_threads`
below — without it, archiving would be a way of losing answers.

##### Campaigns

```php
'bulk' => [
    'enabled' => false,
    'permission' => null,          // null = messaging.permissions.manage
    'per_minute' => 30,            // sends per scheduler run (the command's default --budget)
    'send_interval_ms' => 2000,    // the gap between two sends; also caps a run at floor(50_000 / this)
    'per_day' => 100,              // per LINE per day, across every campaign on it; 0 = unlimited
    'max_recipients' => 500,       // per campaign, refused above
    'footer' => 'Reply STOP to opt out.',
    'footer_required' => true,     // the server appends the footer unless the body already contains it
    'archive_threads' => true,     // a thread created by a campaign send is archived until the client replies
    'max_retries' => 30,           // retryable transport failures per recipient before it is marked failed
],
```

Three new tables (`sms_campaigns`, `sms_campaign_recipients`, `sms_opt_outs` —
all named through `messaging.tables`), so re-publish and migrate:

```bash
php artisan vendor:publish --tag=visns-packages-migrations
php artisan migrate
```

**THE PACKAGE REGISTERS NO SCHEDULE.** Nothing sends until the application
schedules the command, which is the right way round — a package that scheduled
work in somebody else's application would be texting clients from a deployment
that had only meant to upgrade a dependency:

```php
$schedule->command('sms:send-campaigns')->everyMinute()->withoutOverlapping();
```

`withoutOverlapping()` is belt to the sender's own braces: it holds
`Cache::lock('sms:send-campaigns')` for the length of a run precisely so a
deployment that forgets the scheduler option still cannot text anybody twice.

##### One recipient at a time, into an ordinary thread

Every send goes through `SmsService::sendToNumber` — the same path a staff
member's own message takes — so each recipient gets a **real thread**, and their
reply lands in the inbox beside every other conversation rather than in a
broadcast tool nobody opens.

Drip-feeding is a **ceiling on damage** as much as on throughput: a mistake
spotted two minutes in has cost sixty texts rather than four hundred, and Pause
is exact because nothing is in flight anywhere else.

A campaign's life is `draft → sending ⇄ paused → completed`, plus `cancelled`
from any of the first three. Two things stop a run early, and both are statements
about the transport rather than about a recipient:

- **not connected** — the campaign is paused with a sentence saying so. Nothing
  is marked failed, because nothing was tried.
- **a retryable failure** — a 429, a 5xx, or a request that never completed. The
  recipient stays `pending`, `retries` goes up, and the run ends; next minute
  tries again, up to `max_retries`. Everything else (a 4xx, a number Zoom will
  not take) fails that recipient and the run carries on, because a 4xx is exactly
  as true in a minute's time.

`SmsSendResult` gained a `retryable` flag for this, defaulting to **false**, so
every transport that has not thought about the question — including an
application's own — behaves exactly as it did.

###### Pacing (4.15.1)

**Zoom's published rate limits are not the constraint.** Phone endpoints allow
20 requests a second on a Pro account (10 on a Medium endpoint), and sending
anywhere near that would sit inside every published limit and still be wrong:
Zoom applies an **unpublished per-user daily SMS cap** — community reports put
it between 20 and 100 — and carriers filter on shape, dropping a burst of
near-identical texts from one mobile number *silently*. The sender is therefore
paced to look like a person texting, by `Services\Sms\SmsBulkPacing`:

- **`send_interval_ms`** — the gap between two sends (a skipped recipient costs
  none: nothing reached the provider). It also caps a run at
  `floor(50_000 / interval)`, so its sends and its sleeps fit inside the
  scheduler's minute — overshooting makes `withoutOverlapping()` skip the next
  tick entirely. `sleepBetweenSends()` is `protected` so a test can count the
  delays instead of taking them.
- **a per-line cooldown on a 429** — `Retry-After` honoured (seconds or an
  HTTP-date), 60 s when absent, capped at 15 minutes, at
  `messaging:bulk:cooldown:{line_id}`. Later runs skip that line's campaigns as
  `retry_wait` **without touching a recipient or their `retries`**. A 5xx cools
  nothing.
- **`per_day`** — per line, across every campaign on it, counted off the
  recipients' `sent_at` in the application's timezone. Reaching it **never
  pauses** a campaign: it stays `sending` and resumes after local midnight.

Every campaign payload carries **`waiting`** — null, or
`{reason: 'cooldown'|'daily_allowance', until, message}` with the sentence built
server-side — and **`eta`** (`{minutes, label, at}`), whose minutes account for
both the interval and the allowance.

##### Rendering, and the footer

`{name}`, `{first_name}`, `{last_name}`, and `{any_column}` from the imported
row's `extra` (matched case-insensitively, with spaces folded to underscores, so
a `Renewal Date` header answers both `{Renewal Date}` and `{renewal_date}`). An
**unknown placeholder resolves to an empty string** rather than being left on
screen: `Hi , your review` reads as a typo, `Hi {frist_name}, your review` reads
as an organisation that does not know what it is doing — and the preview endpoint
exists so the typo is caught before four hundred people see it.

**The footer is appended by the SERVER**, on a line of its own, unless the
rendered body already contains it (case-insensitively). It is snapshotted onto
the campaign at create time, so a config change next month cannot rewrite what
was sent last month — and the body cap is `max_body_length` **minus the footer
and its newline**, enforced at create rather than discovered from the transport
one recipient at a time.

`Support\SmsSegments` counts what the carrier will bill: **GSM-7 160/153**, or
**UCS-2 70/67** the moment one character is outside the basic GSM alphabet. One
curly apostrophe takes a 158-character message from one segment to three, which
is the single most useful thing the preview says. The GSM escape table
(`^{}[]~|\` and €) is deliberately counted as UCS-2 — an over-count tells
somebody their message is dearer than it is; an under-count is a bill they did
not expect.

##### Archived until they reply

With `archive_threads` on, a thread a campaign **creates** is archived
immediately, so four hundred one-way texts do not bury the conversations somebody
is actually having. An inbound message un-archives it. A thread that already has
an inbound message — somebody the practice has been texting all week, who happens
to be on the list — is never archived by a campaign.

##### Endpoints

`/opt-outs` carries the **manage** permission; `/campaigns` carries
`bulk.permission`, falling back to manage. Worth separating: "may run the inbox"
and "may text every client at once" are different risks, and only one of them is
undoable.

| Method | URI | What it does |
| --- | --- | --- |
| GET | `{base}/campaigns` | `{campaigns: [], settings: {per_minute, per_run, send_interval_ms, per_day, max_recipients, footer, footer_required, max_body_length, schedule, quiet_hours}}` |
| POST | `{base}/campaigns` | `{line_id, name, body, recipients: [{name?, number, extra?}]}` → 201 `{campaign, report}` |
| POST | `{base}/campaigns/preview` | `{body, recipients}` → `{previews: [{name, number, body, segments}]}` — the first 3, rendered exactly as the sender would |
| GET | `{base}/campaigns/{id}` | `{campaign}` |
| GET | `{base}/campaigns/{id}/recipients` | `?status=&page=`, 50 a page, with `meta` |
| POST | `{base}/campaigns/{id}/start` | draft\|paused → sending. `started_at` is stamped once. |
| POST | `{base}/campaigns/{id}/pause` | sending → paused |
| POST | `{base}/campaigns/{id}/cancel` | → cancelled; pending recipients become `skipped` |
| POST | `{base}/campaigns/{id}/retry-failed` | failed → pending, retries reset; a completed campaign goes back to sending |
| DELETE | `{base}/campaigns/{id}` | **drafts only** (422 otherwise) |
| POST | `{base}/campaigns/{id}/test` | `{to}` → one real text of the first message, from the campaign's line (4.34.0) |
| POST | `{base}/campaigns/{id}/duplicate` | → 201 a new draft built from this one, `{campaign, report}` (4.34.0) |
| GET | `{base}/campaigns/{id}/export` | every recipient as CSV (4.34.0) |
| GET | `{base}/opt-outs` | `?search=`, newest first, 200 max |
| POST | `{base}/opt-outs` | `{number, note?}` → 201 |
| DELETE | `{base}/opt-outs/{id}` | opt a number back in |

**The `report` is returned on SUCCESS, not as an error**, and it is the point of
the create endpoint: a list of four hundred rows out of a spreadsheet contains a
landline, a blank and somebody who unsubscribed last month, and none of those
should stop the other 397 — but every one has to be named, or somebody texts 397
people believing they texted 400.

```json
{ "accepted": 397,
  "invalid": [{ "row": 3, "name": "Larry", "number": "08 9375 2549", "reason": "not a mobile number" }],
  "duplicates": 1,
  "opted_out": [{ "name": "Gone Away", "number": "+61411111111" }] }
```

`row` is 1-based and names the row in the person's own spreadsheet. An
opted-out number is **not stored as a recipient at all** — a skipped row on the
list would look exactly like somebody the practice intended to text. Nothing is
written until the whole list has been judged: zero usable rows, or more than
`max_recipients`, is a 422 and leaves no campaign behind.

Illegal transitions answer **422 with a sentence** naming what the campaign is
("A completed campaign cannot be started."), never a silent no-op.

##### Sending a test (4.34.0)

`POST {base}/campaigns/{id}/test` with `{to}` texts that one number **exactly
what the first recipient (lowest id) will receive**: the same renderer, their
merge values, the campaign's footer. With nobody on the list yet the merge
fields render blank, which is itself worth seeing before four hundred people do.

It goes **from the campaign's own line and no other** (never a pool number),
through `SmsSystemSender` with the new `any_owner` option, so it is a real text:
it counts against the line's day in `SmsLineUsage` and is recorded in
`sms_system_messages` with purpose `campaign_test`. It makes **no thread and no
inbox message**, and touches no recipient, counter or status. Quiet hours never
hold it: the person pressing it is looking at their phone.

```json
{ "ok": true,
  "message": "Test sent to ••• 123 from Reception.",
  "used_recipient": "Jane Citizen",
  "used_label": "Filled in with Jane Citizen's details." }
```

`used_recipient` is null and `used_label` says "No recipients yet, so merge
fields are blank." on an empty list. A send that did not go is
`200 {ok: false, reason}`. Refusals: a cancelled campaign is **409**; `to`
unreadable, not a mobile, or on the line owner's opt-out register is **422** on
`errors.to`; more than five tests of one campaign by one person in ten minutes
is **429** `{message}`. The number is normalised exactly as an imported list's
is. `SmsSystemSender::send()`'s `line` option still refuses a client's line
unless `any_owner` is true, and a named line is never retried on another, so
every existing caller behaves as it did.

##### Duplicating (4.34.0)

`POST {base}/campaigns/{id}/duplicate` copies a campaign in any status into a
new **draft**: `<name> (copy)` (trimmed to fit 191 characters), the same body,
today's footer, and the same line **only while `lineQuery()` still answers for
it and it is active** (422 on `line_id` otherwise). The recipients (name,
number, merge data) are judged again exactly as a newly imported list is:
today's opt-out register, duplicates, unreadable numbers, `max_recipients`.
Nothing else carries over: no schedule, no stamps, no counters. The answer is
201 with show()'s `campaign` plus the create endpoint's `report`, so the screen
can say who was left out.

##### Quiet hours (4.34.0)

```php
'campaigns' => [
    'quiet_hours' => ['start' => '20:00', 'end' => '08:00'], // app.timezone wall clock; null = off
    'reply_window_days' => 7,                                 // what Replied counts, below
],
```

Between `start` and `end` a campaign that is `sending` **sends nothing**,
stays `sending`, and carries on by itself when the window opens. Like the
pacing it pauses nothing, touches no recipient, spends no retry and never reads
or writes a cooldown; the run reports `quiet: true` and the command says so.
Scheduled campaigns are still promoted on time inside the window (they start,
then wait), so the scheduling grace never reads the wait as lateness. A window
whose start is later than its end crosses midnight; a blank, malformed or equal
start and end turns the rule off. `Support\SmsQuietHours` is the one rule and
every sentence.

Scheduling a `send_at` inside the window is **422** on `errors.send_at`: "That
time is inside quiet hours (20:00 to 08:00). Pick a time between 08:00 and
20:00." Starting now inside the window is allowed; the campaign payload (list
row and show) carries **`waiting_label`**, "Quiet hours: sending resumes at
08:00." while it is sending and held, else null. The list's `settings` carries
`quiet_hours: {enabled, start, end, label}`. One-to-one texts, login codes and
tests are never held.

##### Results and export (4.34.0)

`GET {base}/campaigns/{id}` carries `campaign.results`, in this order:

```json
[{ "key": "sent", "label": "Sent", "value": 1234, "value_label": "1,234" },
 { "key": "failed", "label": "Failed", "value": 3, "value_label": "3" },
 { "key": "skipped", "label": "Skipped", "value": 2, "value_label": "2" },
 { "key": "replied", "label": "Replied", "value": 41, "value_label": "41" },
 { "key": "opted_out", "label": "Opted out", "value": 5, "value_label": "5" }]
```

and `campaign.results_note`, "Replied counts texts back within 7 days; replies
stay in the inbox." **Replied** is a sent recipient who wrote back on the same
conversation the text went into, after their own send and within
`reply_window_days`: a text to another of the practice's numbers is another
conversation and does not count. **Opted out** is a sent recipient whose number
was added to the line owner's register after their send. Both are EXISTS
subqueries, one query each per campaign (`Services\Sms\SmsCampaignResults`), and
the recipients endpoint's rows carry the same two facts as `replied` and
`opted_out` for the page served.

`GET {base}/campaigns/{id}/export` streams every recipient as CSV
(`text/csv; charset=UTF-8`, a UTF-8 byte order mark so Excel reads names,
`attachment; filename="<name-slug>-recipients.csv"`, `Cache-Control: no-store`):
Name, Number (E.164 as stored), Status, Sent at (app timezone, `Y-m-d H:i`),
Error, Replied, Opted out, then one column per merge field the recipients carry,
sorted. A text cell starting with `=`, `+`, `-`, `@`, a tab or a carriage return
is written with a leading `'` so a spreadsheet does not run it. A campaign
outside the controller's scope is the same 404 as on every other action.

##### Templates for a client (4.34.0)

`SmsTemplateController` gained the hooks the campaign controller has:
`templateQuery()` (the house's templates), `templateOwner()` (what a new one is
stamped with, `client_id` null) and `mayManageTemplates()` (Messaging Manage).
Every action goes through them, so a host extends the class, points them at one
client and gets that client's templates and nobody else's (another's is a 404).
The owner is written with `forceFill` from the hook, never from the request.
Template rows carry `segments_label` ("1 text", "2 texts").


#### Client-owned lines

Since 4.19.0 a line has an **owner**. `sms_lines.client_id` NULL is the
**house** — the application's own numbers, which is every line that existed
before — and an id is one of the host application's clients, texting from
**their own** Zoom tenant. Run the `2026_10_14_100000_add_client_scope_to_sms_tables`
migration (idempotent and guarded; until it has run, every line, template,
opt-out and OAuth connection simply reads as the house's).

| Column | Meaning |
| --- | --- |
| `sms_lines.client_id` | NULL = house; an id = that client's line |
| `sms_lines.oauth_connection_id` | the client's own user-level `zoom_sms` connection |
| `sms_opt_outs.client_id` | `0` = the house's register; unique on `(client_id, number)` |
| `sms_templates.client_id` | NULL = the house's templates |
| `sms_campaigns.created_by_name` | who built it when `user_id` is null (a portal user is not in `users`) |
| `oauth_connections.client_id` | NULL = the house's connection for that provider |

**Staff never see a client's line**, manage permission or not: `SmsLine::scopeVisibleTo`
(and `SmsThread`'s mirror of it), `SmsAccess::lineIds()`, `GET {base}/lines`,
the line settings screen, the templates screen, the house campaign and opt-out
endpoints and the broadcast channel are all house-only. `SmsLineResolver` never
answers a client line, so login codes and reminders always come from a house
number, and `sms:sync-lines` never touches one. `SmsLine::findByNumber()` is
unchanged — inbound routing is by number across every owner.

**A client line sends on the client's own connection or not at all.**
`ZoomSmsClient::sendSms()` takes the line as a fifth argument: a house line
(or none) behaves exactly as before; a client line uses its `oauth_connection_id`
while that connection is active and the client's, otherwise
`OAuthConnection::getActiveConnection('zoom_sms', $clientId)`, and with neither
it answers `not_connected` — nothing reaches Zoom, the message is stored
`not_connected`, and a campaign on that line pauses with
`ZoomSmsClient::CLIENT_NOT_CONNECTED` as its reason. It never falls back to the
house's connection or the Server-to-Server app.

`OAuthConnection::getActiveConnection($provider, ?int $clientId = null)` and
`storeConnection($provider, $tokens, $metadata = [], ?int $clientId = null)`:
null is the house (every existing caller), and storing a client's connection
deactivates only that client's previous one.

**Opt-outs are per sender.** `SmsOptOuts::isOptedOut()`, `optedOutAmong()`,
`record()` and `release()` take a client id last (default `0`, the house). A
STOP on a client's line is recorded against that client; a client's campaign
checks the client's register, the house's checks the house's.

##### The hooks a host overrides

A host gives a client the campaign screen by **extending** the package's
controllers and mounting the subclass behind its own guard and routes — the
same code, scoped. Every action goes through these protected methods:

```php
class PortalSmsCampaignController extends \Visnsstudio\VisnsPackages\Controllers\SmsCampaignController
{
    // The lines a campaign may be created on. Default: SmsLine::query()->house().
    protected function lineQuery(Request $request): Builder
    {
        return SmsLine::query()->forClient($request->user('portal')->customer_id);
    }

    // Default: campaigns on lineQuery()'s lines (soft-deleted lines included),
    // so overriding lineQuery() alone already narrows the campaigns.
    // protected function campaignQuery(Request $request): Builder

    // Whose opt-out register an import is judged against. Default 0.
    protected function optOutClientId(Request $request): int
    {
        return (int) $request->user('portal')->customer_id;
    }

    // Who created it. Default: the request's user. A portal user is NOT a row
    // in `users`, so answer user_id/user null and name them instead.
    protected function actor(Request $request): array
    {
        return ['user_id' => null, 'created_by_name' => 'Dana Client', 'user' => null];
    }
}
```

`SmsOptOutController` has `optOutClientId()` and `actor()` the same way.
Outside the scope is a 404 (a campaign, an opt-out row) or a 422 *"That line is
not available."* (a `line_id` on create) — never a 500 and never a 403, so
another client's records cannot be confirmed to exist. Permissions stay the
route's business. Campaign payloads carry `user_name`, and a campaign with no
user but a `created_by_name` answers `user: {id: null, name: …}` so the
existing screen's "created by" line still reads.

`sms:send-campaigns` already walks every sending campaign, so client campaigns
need no scheduling of their own.

##### Webhook secrets

A client's replies, STOPs and delivery receipts arrive at the same webhook
endpoint from the **user-level SMS app's** event subscription, signed with that
app's secret token — not the Server-to-Server app's. The signature middleware
therefore accepts any of `Support\ZoomWebhookSecret::candidates()`:

1. the existing secret (`zoom` integration / `call_queue.webhook_secret_token`) — first, unchanged;
2. the `zoom_sms` integration's `webhook_secret` credential, when the host declares that field;
3. `messaging.zoom.webhook_secrets` — a list of any others.

The URL-validation challenge is answered with whichever secret signed it.

##### App Deauthorized

The webhook handles Zoom's **`app_deauthorized`** event, which Zoom's
Marketplace review requires of a published OAuth app: **subscribe the
Marketplace app to "App Deauthorized"** (the same event subscription and URL as
the SMS events). On receipt, every `oauth_connections` row with a `zoom*`
provider whose `metadata.token_user.id` is the deauthorising user — the house's
and any client's — is set inactive, `access_token` is emptied (the column is
NOT NULL), `refresh_token` and `expires_at` are nulled, and `metadata` gains
`deauthorized_at` and `deauthorized_by_zoom: true`. The rows are kept, not
deleted: `sms_lines.oauth_connection_id` points at them and an inactive
connection reads as "needs reconnecting". It is handled whether or not the
messaging module is on, always answers 200, and is ledgered as `deauthorized`
with `{user_id, connections}` (0 for a user never stored) — never the
signature or a token.

#### Things a front end has to know

- **Status first.** `GET {base}/status` says whether anything is actually
  connected. Under the null transport a send still succeeds (201) and comes back
  with `status: "not_connected"` and an `error` string — render it greyed out
  with the reason, do not treat it as a failure to retry.
- **Message statuses** are `queued`, `sent`, `delivered`, `failed`, `received`,
  `not_connected`. Only `failed` carries something worth showing as an error
  badge; `not_connected` is an explanation, not a fault.
- **Threads page backwards**, by `before=<message id>`, not by page number — a
  conversation grows at the end and a page number would shift under the reader.
- **Opening a thread marks it read.** There is no separate call to make unless
  you are marking it read without opening it.
- **`unread_count` is null in a broadcast payload and a number everywhere else.**
- **A thread you cannot see is a 404**, never a 403 — including on PUT and on the
  message endpoints.
- **`opted_out` rides every thread payload** and is a LABEL, not a gate. Say so
  above the compose box; do not disable it. An opt-out stops bulk, and a staff
  member answering somebody who has written in is a conversation.

### Billing (Stripe subscriptions)

Added in 4.21.0. Self-service subscriptions to a host application's features:
staff keep a catalogue in the CRM, the module pushes it to Stripe as Products
and Prices, a buyer subscribes through hosted Checkout and manages it in
Stripe's hosted Customer Portal, and a signed webhook keeps our mirror of each
subscription in step. One Stripe Subscription per feature. Off by default.

> **The entitlement rule, and its one reading.** A billable party has a
> feature while EITHER a mirrored subscription for it (in the current Stripe
> mode) is `active`, `trialing` or `past_due`, its period has not ended **and
> its first payment has settled**; OR a comp for it has started and not
> ended. `past_due` keeps access while Stripe retries; `canceled` and
> `unpaid` end it. `Entitlements::has($billable, 'feature_key')` is the only
> place this is decided; `why()` says why for a screen.

> **Subscribing over a dated comp.** A party on a comp with an end date (the
> `migrated` notice period, say) may subscribe before it ends. When the end is
> at least 48 hours away it goes to Stripe as `subscription_data.trial_end`,
> so billing starts the day the comp would have ended; the trial checkout
> completes `no_payment_required`, which fulfils only for a checkout we sent
> with a trial, and stretches the comp to 7 days past the trial's end while
> the first payment settles. The first settled payment ends the comp
> (`end_reason = first_payment`). A comp with no end date still refuses (409),
> as does any subscription Stripe still holds for the feature.

> **A feature switches on only when money moves.** Fulfilment acts on a
> Checkout Session whose `payment_status` is `paid`
> (`checkout.session.completed`, or `checkout.session.async_payment_succeeded`
> for AU BECS direct debit), or on `invoice.paid` with money on it. A direct
> debit still clearing grants nothing, whatever the subscription's status says.

```php
'billing' => [
    'enabled' => true,
    'integration' => 'stripe',                 // the Settings → Integrations card
    'currency' => 'aud',
    'tax_rate_id' => env('BILLING_STRIPE_TAX_RATE_ID'),   // fallback; the card's field wins
    'tax_percentage' => 10,                    // what the probe expects (exclusive)
    'portal_configuration_id' => null,         // bpc_..., null = the account default
    'collect_tax_id' => true,                  // ABN at Checkout
    'integration_identifier' => 'visns_billing_qhzmtrwk', // one fixed value, every session
    'lookup_key_prefix' => 'visns',            // <prefix>_<key>_monthly|annual
    'success_path' => '/portal/portal?section=billing&checkout={CHECKOUT_SESSION_ID}',
    'cancel_path' => '/portal/portal?section=billing',
    'return_path' => '/portal/portal?section=billing',
    'open_checkout_hours' => 24,
    'uris' => ['base' => 'ajax/billing', 'webhook' => 'api/billing/stripe/webhook'],
    'routes_middleware' => ['web', 'auth'],
    'webhook_middleware' => ['api'],
    'permissions' => ['manage' => 'Settings'],
    'hooks' => ['billable' => App\Helpers\BillingCustomers::class],
    'tables' => [
        'features' => 'billing_features', 'customers' => 'billing_customers',
        'subscriptions' => 'billing_subscriptions', 'checkouts' => 'billing_checkouts',
        'comps' => 'billing_comps', 'events' => 'billing_events',
        'entitlement_log' => 'billing_entitlement_log',
    ],
],
```

**Keys.** Nothing secret is in config. With the module on, the package declares
a `stripe` integration (unless the host declares its own) with five fields:
`restricted_key` (secret), `webhook_secret` (secret), `livemode` (`test` /
`live`), `tax_rate_id`, `portal_configuration_id`. A secret key (`sk_`) is
refused with a 422 when it is saved, and again before any client is built; the
mode must agree with the key's prefix. `Services\Billing\StripeClientFactory`
builds a `StripeClient` instance (never the global key) pinned to
`StripeClientFactory::API_VERSION` = `2026-10-28.endive`, stripe-php 22.1.0's
own version. Create the Workbench endpoint at that version.
`Services\Billing\Probes::stripe` is the card's Test connection: it reads
`/v1/balance` and, if set, checks the tax rate is active, 10% and exclusive.

**The host hook.** `hooks.billable` names a class implementing
`Contracts\BillableResolver`. The billable party is any Eloquent model (the
host's client); the package stores it as a morph and never names the class.

```php
interface BillableResolver
{
    public function resolve(Request $request): ?Model;           // the portal session's party
    public function canManage(Request $request, Model $billable): bool; // may commit it to a charge
    public function find(string $type, int $id): ?Model;         // a stored morph back; refuse types you do not bill
    public function describe(Model $billable): array;            // ['name' => ..., 'email' => ...] for the Stripe Customer
}
```

**The webhook.** `POST api/billing/stripe/webhook`, behind
`billing.stripe-signature` (`Webhook::constructEvent`, raw body, 300 s
tolerance; no secret 401, bad or stale signature 400). Outside session and CSRF;
a host with a deny-by-default route guard must open this path. Events are
ledgered in `billing_events` by id (no payload), a redelivery answers 200
`duplicate`, a handler that throws answers 500 so Stripe retries and the retry
runs again. Every handler re-reads Stripe, so order does not matter, and
resolves through Stripe's object graph (session → subscription → customer →
`billing_customers`, price → product → `billing_features`; charges, disputes
and fraud warnings through PaymentIntent → InvoicePayment → invoice);
subscription metadata is a fallback only. Subscribe the endpoint to:
`checkout.session.completed`, `checkout.session.async_payment_succeeded`,
`checkout.session.async_payment_failed`, `checkout.session.expired`,
`customer.subscription.created|updated|deleted`, `invoice.paid`,
`invoice.payment_failed`, `charge.refunded`, `charge.dispute.created`,
`radar.early_fraud_warning.created`, `customer.updated`. Refunds, disputes and
fraud warnings revoke nothing; they dispatch `Events\BillingAttention` (ids
only), as does a handler that throws (`kind = handler_failed`, with the event
id and `eventType`). Every gain or loss of a feature writes `billing_entitlement_log` and
dispatches `Events\BillingEntitlementChanged`.

**Staff API** (`routes_middleware` + `permission:<permissions.manage>`):

| Route | Does |
| --- | --- |
| `GET ajax/billing/status` | configured, mode, webhook secret set, tax rate, resolver, API version, webhook URL, last event |
| `POST ajax/billing/probe` | `Probes::stripe` on the stored credentials |
| `GET ajax/billing/features` | the catalogue, with Stripe ids and `needs_sync` |
| `POST ajax/billing/features` | create: `key` (fixed), `name`, `blurb`, `monthly_amount_cents`, `annual_amount_cents`, `available`, `sort_order`; amounts ex GST, ≥ 50 |
| `POST ajax/billing/features/{id}` | edit (never `key`, never Stripe ids) |
| `POST ajax/billing/features/{id}/sync` | push to Stripe; a changed amount makes a new Price and archives the old |
| `GET ajax/billing/billables/{type}/{id}` | entitlements, customers, subscriptions, comps, recent checkouts |
| `POST ajax/billing/billables/{type}/{id}/comps` | grant `{feature, reason, ends_at?}`; 409 while Stripe bills for it |
| `POST ajax/billing/comps/{id}/end` | end a comp (sets `ends_at`; rows are never deleted) |
| `GET ajax/billing/events` | the webhook ledger, `?outcome=` / `?type=` |

**The buyer's side** is `Controllers\BillingPortalController`, which the package
does **not** route. Extend it, override its protected hooks (`billable()`,
`mayManage()`, `successUrl()`, `cancelUrl()`, `returnUrl()`, `actorId()`), and
mount it behind your own client guard:

```php
Route::middleware(['web', 'auth:portal'])->prefix('portal/ajax/billing')->group(function () {
    Route::get('/', [PortalBillingController::class, 'features']);                    // list, prices, state
    Route::post('/checkout', [PortalBillingController::class, 'checkout']);           // {feature, interval} → {url}
    Route::get('/checkout/{session}', [PortalBillingController::class, 'checkoutStatus']); // the success-page poll
    Route::post('/manage', [PortalBillingController::class, 'manage']);               // Customer Portal → {url}
});
```

Each feature in the `features` answer carries `can_subscribe` (about the
party; `can_manage` says whether this person may press it), `included_until`
(a current comp's end, or null) and `billing_starts_at` (when Stripe would
first charge on subscribing now, or null for at checkout), from the same
`Checkouts::eligibility()` that `checkout` refuses by.

Answers: unconfigured `200 {ok:false, reason:'unconfigured'}`; Stripe down
`200 {ok:false, reason:'stripe_unavailable'}`; may not manage 403 with a
sentence; another party's checkout the same 404 as an invented one; already
included or a debit still clearing 409; anything fixable 422 with a sentence.
The poll calls the same `Fulfilment::fromCheckout()` as the webhook. Redirect
URLs are built from `config('app.url')`, never the request host. Checkout
Sessions are `mode: subscription`, carry `client_reference_id` (our checkout
id), the GST rate as `subscription_data.default_tax_rates`, the fixed
`integration_identifier`, and **no `payment_method_types`** (methods are set in
the Dashboard). An open session for the same feature is resumed rather than
duplicated.

**Testing.** stripe-php has its own HTTP client, so `Http::fake()` and
`preventStrayRequests()` never see it. Use the `Tests\FakesStripe` trait (in
`src/Tests`, so a host's tests can use it too):

```php
use Visnsstudio\VisnsPackages\Tests\FakeStripe;
use Visnsstudio\VisnsPackages\Tests\FakesStripe;

$stripe = $this->fakeStripe();     // installed via ApiRequestor::setHttpClient()
$stripe->on('GET', '/v1/subscriptions/*', fn ($params, $request) => FakeStripe::subscription('sub_1', 'cus_1', 'price_1', 'prod_1'));
$this->postStripeEvent($this->stripeEvent('invoice.paid', FakeStripe::invoice('in_1', 'sub_1')), 'whsec_...');
$stripe->assertSent('POST', '/v1/checkout/sessions', fn ($p) => $p['mode'] === 'subscription');
```

An unscripted request throws. A request breaking Stripe's rules (any
`payment_method_types`, a secret key, another API version, `customer` with
`customer_email`, tax id collection without `customer_update[name]=auto`, a
Price amount edit) is answered with Stripe's 400 and fails the test at
teardown even if the code swallowed it.

### Middleware aliases

The package fills in the aliases its own routes need — `zoom-webhook` and
`zoom_webhook` (both spellings, so route definitions move across untouched),
`billing.stripe-signature` and, when Spatie is installed, `permission`. Each is only registered **if the
application has not already claimed that name**: service providers boot after an
application's own middleware registration, so a package that registered
unconditionally would always win and silently change what every route carrying
that name does.

`accept-json` is the exception and is still registered unconditionally — it
predates this rule, and changing it would alter which class an existing
consumer's routes resolve to.

### Testing

```bash
composer test          # the package's own suite, on Testbench + SQLite
```

The older tests under `tests/Unit` and `tests/Feature` extend `Tests\TestCase`
and build `App\Models\User` factories — they only run from inside a consuming
application, and are kept in an opt-in `Legacy` suite.

The dev dependencies pin **Testbench 10 / Laravel 12**, deliberately: the package
supports `>=11`, but session, guard and cookie behaviour differ between the two
majors (see *Sessions and CSRF across a login*), and a suite that resolves the
older major will happily green-light code that is broken for a consumer on the
newer one. Test against the major your consumers run.

## File Management

The package includes a `File` model that supports polymorphic relationships, allowing you to attach files to any model in your application.

The `File` model provides methods for:

-   Storing file metadata
-   Generating file URLs
-   Managing file relationships

## User Model

The package provides a User model that can be used in your projects. This allows you to standardize your User model across multiple projects and makes it easier to update functionality in one place.

### Using the Package User Model

There are two ways to use the package's User model in your projects:

#### Option 1: Use the Package User Model Directly

You can configure your application to use the package's User model directly by setting the `user_model` configuration option in `config/visns-packages.php`:

```php
'user_model' => 'Visnsstudio\\VisnsPackages\\Models\\User',
```

Or by setting the `VISNS_USER_MODEL` environment variable:

```
VISNS_USER_MODEL=Visnsstudio\\VisnsPackages\\Models\\User
```

#### Option 2: Use the UsePackageUser Trait

If you need to customize the User model in your project but still want to inherit functionality from the package's User model, you can use the `UsePackageUser` trait:

```php
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use OwenIt\Auditing\Contracts\Auditable;
use Visnsstudio\VisnsPackages\Traits\UsePackageUser;

class User extends Authenticatable implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    use HasApiTokens, HasFactory, Notifiable, HasRoles;
    use UsePackageUser; // Add this trait to inherit package functionality

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'dashboard_settings',
        'provider',
        'provider_id',
        'provider_token',
        'provider_refresh_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'signature',
        'disabled',
    ];

    // You can override or add methods as needed
}
```

The `UsePackageUser` trait provides the following functionality:

-   `loadableRelations()` - Returns the relations that should be loaded with the user
-   `validationRules()` - Returns validation rules for the user model
-   `settings()` attribute - Returns user settings based on environment variables
-   `scopeCustomOrder()` - Scope for ordering users
-   `scopeCustomSearch()` - Scope for searching users
-   `scopeActive()` - Scope to filter only active (not disabled) users
-   `scopeDisabled()` - Scope to filter only disabled users
-   `twoFactorRememberTokens()` - Relationship to two-factor remember tokens

You can extend the default loadable relations by adding additional relations to the `user_additional_loadable_relations` configuration option in `config/visns-packages.php`:

```php
'user_additional_loadable_relations' => ['profile', 'settings', 'customRelation'],
```

This will merge these additional relations with the default `roles.permissions` relation.

#### Dynamic Relationships

You can also define dynamic relationships for the User model in the configuration file. This allows you to add relationships to the User model without having to create a custom User model class. The package will automatically create the relationship methods based on the configuration.

To define dynamic relationships, add them to the `user_dynamic_relationships` configuration option in `config/visns-packages.php`:

```php
'user_dynamic_relationships' => [
    'profile' => [
        'type' => 'hasOne',
        'model' => 'App\\Models\\Profile',
        'foreign_key' => 'user_id',
        'local_key' => 'id',
    ],
    'posts' => [
        'type' => 'hasMany',
        'model' => 'App\\Models\\Post',
        'foreign_key' => 'user_id',
        'local_key' => 'id',
    ],
    'tags' => [
        'type' => 'belongsToMany',
        'model' => 'App\\Models\\Tag',
        'pivot_table' => 'user_tag',
        'pivot_foreign_key' => 'user_id',
        'pivot_related_key' => 'tag_id',
    ],
],
```

The package supports all Laravel relationship types:

-   `hasOne`
-   `hasMany`
-   `belongsTo`
-   `belongsToMany`
-   `morphOne`
-   `morphMany`
-   `morphToMany`

Each relationship type requires different parameters. See the Laravel documentation for more information on the parameters for each relationship type.

These dynamic relationships will be automatically added to the `loadableRelations` array, so they will be loaded when using the `load()` method on the User model.

## User Management

The package includes functionality to disable user accounts, which prevents users from logging in. When a user is disabled, they will receive an error message when attempting to log in.

### Disabling Users

You can disable a user by setting the `disabled` field to `true`:

```php
$user = User::find(1);
$user->disabled = true;
$user->save();
```

You can also use the provided scopes to filter users:

```php
// Get only active (not disabled) users
$activeUsers = User::active()->get();

// Get only disabled users
$disabledUsers = User::disabled()->get();
```

### User Management API

The `UserController` provides methods for managing user profiles and notifications:

-   `profile` - Gets the user's profile
-   `notifications` - Gets the user's unread notifications
-   `notificationTable` - Gets paginated notifications
-   `markAsRead` - Marks notifications as read

## Role & Permission Management

The package integrates with Spatie's Laravel Permission package to provide role and permission management:

### Permission Management

The `PermissionController` provides methods for managing permissions:

-   `index` - Lists all permissions
-   `store` - Creates a new permission
-   `show` - Gets a specific permission
-   `update` - Updates a permission
-   `destroy` - Deletes a permission
-   `table` - Gets paginated permissions for tables
-   `dropdown` - Gets permissions for dropdown lists

### Role Management

The `RoleController` provides methods for managing roles:

-   `index` - Lists all roles
-   `store` - Creates a new role
-   `show` - Gets a specific role
-   `update` - Updates a role
-   `destroy` - Deletes a role
-   `table` - Gets paginated roles for tables
-   `dropdown` - Gets roles for dropdown lists

## Report Builder

The package includes a powerful report builder system that allows users to create custom reports by exploring the database schema, selecting tables and columns, configuring joins and filters, and executing SQL queries. Reports can be exported to CSV, Excel (XLSX), and PDF formats.

### Database Schema Exploration

The `ReportBuilderController` provides methods for exploring the database schema:

-   `getTables` - Gets all tables in the database
-   `getTablesSimple` - Gets simplified list of tables
-   `getTableColumns` - Gets columns for a specific table
-   `getAllTablesAndColumns` - Gets all tables and their columns
-   `getTableRelationships` - Gets relationships for a specific table
-   `getColumnTypeInfo` - Gets detailed type information for a specific column
-   `getSuggestedJoins` - Gets AI-powered join suggestions between tables
-   `getJsonFieldKeys` - Extracts keys from JSON columns in your data

### Report Configuration

Users can create custom reports by:

1. Selecting a main table
2. Adding columns from the main table and joined tables
3. Configuring table joins (INNER, LEFT, RIGHT)
4. Adding filters with various operators
5. Setting up sorting and grouping

The report configuration is stored as a JSON object in the `detail` field of the `report_builders` table.

### Executing Reports

The `executeQuery` method in the `ReportBuilderController` allows executing a report by:

1. Accepting a report configuration or a saved report ID
2. Building a dynamic SQL query based on the configuration
3. Executing the query and returning the results

Example request to execute a report:

```javascript
fetch('/ajax/reportBuilder/execute', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        query: {
            mainTable: 'users',
            columns: [
                { table: 'users', column: 'id' },
                { table: 'users', column: 'name' },
                { table: 'users', column: 'email' },
            ],
            filters: [
                {
                    table: 'users',
                    column: 'created_at',
                    operator: '>',
                    value: '2023-01-01',
                },
            ],
            sorting: [{ table: 'users', column: 'name', direction: 'asc' }],
        },
        limit: 50,
        offset: 0,
    }),
});
```

### Exporting Reports

The Report Builder includes functionality to export report data in CSV or Excel (XLSX) format. The `exportReport` method in the `ReportBuilderController` allows exporting a report by:

1. Accepting a report configuration or a saved report ID
2. Building a dynamic SQL query based on the configuration
3. Executing the query and generating a downloadable file in the requested format

Example request to export a report:

```javascript
// Create a form to handle the file download
const form = document.createElement('form');
form.method = 'POST';
form.action = '/ajax/reportBuilder/export';

// Add CSRF token if needed
const csrfToken = document
    .querySelector('meta[name="csrf-token"]')
    .getAttribute('content');
const csrfInput = document.createElement('input');
csrfInput.type = 'hidden';
csrfInput.name = '_token';
csrfInput.value = csrfToken;
form.appendChild(csrfInput);

// Add report configuration
const queryInput = document.createElement('input');
queryInput.type = 'hidden';
queryInput.name = 'query';
queryInput.value = JSON.stringify({
    mainTable: 'users',
    columns: [
        { table: 'users', column: 'id' },
        { table: 'users', column: 'name' },
        { table: 'users', column: 'email' },
    ],
    filters: [
        {
            table: 'users',
            column: 'created_at',
            operator: '>',
            value: '2023-01-01',
        },
    ],
    sorting: [{ table: 'users', column: 'name', direction: 'asc' }],
});
form.appendChild(queryInput);

// Add format (csv or xlsx)
const formatInput = document.createElement('input');
formatInput.type = 'hidden';
formatInput.name = 'format';
formatInput.value = 'xlsx'; // or 'csv'
form.appendChild(formatInput);

// Submit the form to trigger the download
document.body.appendChild(form);
form.submit();
document.body.removeChild(form);
```

Alternatively, you can export a saved report by providing its ID:

```javascript
const reportIdInput = document.createElement('input');
reportIdInput.type = 'hidden';
reportIdInput.name = 'report_id';
reportIdInput.value = '123'; // The ID of the saved report
form.appendChild(reportIdInput);
```

The exported file will be named with the format `YYYYMMDD_ReportName.format` (e.g., `20230101_UserReport.xlsx`).

### Saving and Managing Reports

The `ReportBuilderController` also provides methods for saving and managing reports:

-   `getReports` - Gets all reports accessible to the user
-   `getReport` - Gets a specific report by ID
-   `saveReport` - Saves a new report
-   `updateReport` - Updates an existing report
-   `deleteReport` - Deletes a report

Users can save their report configurations for later use and share them with other users by making them public.

## PDF Generation

The package includes a powerful PDF generation system supporting both DomPDF and Spatie Laravel PDF (Chrome-based) for generating PDFs from Laravel views or HTML content with customizable options.

### Generating PDFs from Views

The `PDFController` provides a `generatePDF` method that allows you to generate a PDF from a Laravel view:

```javascript
fetch('/ajax/pdf/generate', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        view: 'pdf.invoice',
        data: {
            invoice: {
                /* invoice data */
            },
            customer: {
                /* customer data */
            },
        },
        filename: 'invoice-123.pdf',
        paper: 'a4',
        orientation: 'portrait',
        download: true,
    }),
});
```

### Generating PDFs from HTML

The `PDFController` also provides a `generatePDFFromHTML` method that allows you to generate a PDF from raw HTML content:

```javascript
fetch('/ajax/pdf/generate-from-html', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        html: '<html><body><h1>Hello World</h1></body></html>',
        filename: 'hello.pdf',
        paper: 'a4',
        orientation: 'portrait',
        download: true,
    }),
});
```

### Custom PDF Options

For more advanced use cases, the `PDFController` provides a `generateCustomPDF` method that allows you to specify custom options for the PDF generation:

```javascript
fetch('/ajax/pdf/generate-custom', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        view: 'pdf.report',
        data: {
            /* report data */
        },
        filename: 'report.pdf',
        options: {
            isRemoteEnabled: true,
            isHtml5ParserEnabled: true,
        },
        download: true,
    }),
});
```

### Generating Quote PDFs

The package also provides a specialized method for generating quote PDFs:

```javascript
fetch('/ajax/pdf/generate-quote', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        quote_id: 123,
        template: 'quotes.default',
        download: true
    }),
});
```

### Manual Puppeteer Setup for New Projects

If the automated `php artisan visns:install-chromium` command doesn't work (especially on Laravel Forge servers), you can manually set up Puppeteer:

#### Option 1: Local Project Installation (Recommended for Forge)

```bash
# Navigate to your project directory
cd /path/to/your/laravel/project

# Install Puppeteer locally using Yarn (preferred)
yarn add puppeteer

# Or using npm
npm install puppeteer

# Create cache directory for Puppeteer (if needed)
mkdir -p .cache/puppeteer
```

#### Option 2: System-wide Chrome Installation

For production servers, you can install Chrome system-wide:

```bash
# Ubuntu/Debian systems
wget -q -O - https://dl-ssl.google.com/linux/linux_signing_key.pub | sudo apt-key add -
sudo sh -c 'echo "deb [arch=amd64] http://dl.google.com/linux/chrome/deb/ stable main" >> /etc/apt/sources.list.d/google.list'
sudo apt-get update
sudo apt-get install google-chrome-stable

# Install required dependencies
sudo apt-get install -y \
    libnss3 \
    libnspr4 \
    libatk1.0-0 \
    libatk-bridge2.0-0 \
    libcups2 \
    libdrm2 \
    libdbus-1-3 \
    libatspi2.0-0 \
    libx11-6 \
    libxcomposite1 \
    libxdamage1 \
    libxext6 \
    libxfixes3 \
    libxrandr2 \
    libgbm1 \
    libxcb1 \
    libxkbcommon0 \
    libpango-1.0-0 \
    libcairo2 \
    libasound2
```

#### Option 3: Configure Existing Chromium

If you have Chromium installed (like on your staging server):

```bash
# Add this to your .env file
PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium-browser

# Or for Chrome
PUPPETEER_EXECUTABLE_PATH=/usr/bin/google-chrome-stable
```

#### Deployment Script Integration

For Laravel Forge, add this to your deployment script:

```bash
# If using local Puppeteer installation
yarn install
# or
npm ci

# Ensure Puppeteer can download Chromium (if needed)
yarn add puppeteer
```

#### Troubleshooting

**If you get permission errors:**
- Use local installation instead of global (`yarn add puppeteer` vs `yarn global add puppeteer`)
- Ensure the web server user has access to the Chrome/Chromium binary
- Check file permissions on the executable

**If Chrome/Chromium isn't found:**
- Verify the executable path: `which google-chrome-stable` or `which chromium-browser`
- Set the correct path in your `.env` file using `PUPPETEER_EXECUTABLE_PATH`
- Test the binary: `/usr/bin/google-chrome-stable --version`

**For Laravel Forge specifically:**
- Use local project installation (`yarn add puppeteer`)
- Avoid global installations which often have permission issues
- The automated command handles this setup but may fail due to PATH issues in PHP

### Spatie Laravel PDF (Chrome-based) - Recommended

The package now includes **Spatie Laravel PDF** support for superior PDF generation using Chrome/Chromium. This provides better CSS support, native header/footer functionality, and more reliable rendering.

#### Installation

Spatie Laravel PDF is automatically installed with the package. For Chromium, run the installation command:

```bash
php artisan visns:install-chromium
```

#### Generating Proposal PDFs with Spatie

```javascript
fetch('/ajax/pdf/generate-proposal-spatie', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        proposal_data: {
            // Proposal data object
        },
        template_id: 6,
        branding_id: 1,
        header_config: {
            enabled: true,
            show_phone: true,
            show_email: true,
            show_website: true,
            show_address: false,
            show_abn: false
        },
        filename: 'proposal.pdf',
        download: true
    }),
});
```

**Spatie PDF Features:**
- Superior CSS rendering with Chrome engine
- Native browser header and footer support
- Automatic page numbering in footer ("Page X of Y")
- Company logo display in headers with full URL support
- Better image handling (including S3 images)
- Improved font rendering and layout
- Headers appear on every page except the first (cover) page
- Company information is automatically pulled from branding profiles
- Configurable visibility of contact details (phone, email, website, address, ABN)

### Legacy DomPDF Support

The original DomPDF implementation is still available for backward compatibility:

```javascript
fetch('/ajax/pdf/generate-proposal', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
    },
    body: JSON.stringify({
        proposal_data: {
            // Proposal data object
        },
        template_id: 6,
        branding_id: 1,
        header_config: {
            enabled: true,
            show_phone: true,
            show_email: true,
            show_website: true,
            show_address: false,
            show_abn: false
        },
        filename: 'proposal.pdf',
        download: true
    }),
});
```

The same endpoints are also available via the API with authentication required:

-   `POST /api/pdf/generate`
-   `POST /api/pdf/generate-from-html`
-   `POST /api/pdf/generate-custom`
-   `POST /api/pdf/generate-quote`
-   `POST /api/pdf/generate-proposal` (DomPDF)
-   `POST /api/pdf/generate-proposal-spatie` (Spatie PDF - Recommended)

## Proposal System & Branding Profiles

The package includes a comprehensive proposal generation system with branding profile support. This system allows you to create professional proposal PDFs with customizable templates, company branding, and header configurations.

### Branding Profiles

Branding profiles store company information and visual branding that can be applied to proposals and other documents.

#### BrandingProfile Model Features

The `BrandingProfile` model provides:

- **Company Information**: Name, address, phone, email, website, ABN
- **Visual Branding**: Logo upload, color schemes (primary, secondary, accent), fonts
- **PDF Integration**: Automatic header generation with company details
- **Template Association**: Link branding profiles to proposal templates

#### Company Information Management

```php
// Create or update branding profile with company info
$brandingProfile = BrandingProfile::create([
    'name' => 'LKD Fitouts Brand',
    'company_name' => 'LKD Fitouts CRM',
    'company_info' => [
        'address' => 'Suite 101, 123 Business Street, Sydney NSW 2000',
        'phone' => '(02) 1234 5678',
        'email' => 'info@lkdfitouts.com.au',
        'website' => 'www.lkdfitouts.com.au',
        'abn' => '12 345 678 901',
    ],
    'colors' => [
        'primary' => '#2563eb',
        'secondary' => '#64748b',
        'accent' => '#059669',
    ],
]);

// Get formatted company information
$contactInfo = $brandingProfile->getContactInfo();
$formattedAddress = $brandingProfile->getFormattedAddress();
$cssVariables = $brandingProfile->getCSSVariables();
```

#### Logo Management with S3 Support

The system includes intelligent logo handling for PDF generation:

```php
// The ProposalAssemblyService automatically handles S3 logos
private function ensureLocalImageForPDF($file)
{
    // Downloads S3 images to local temp directory for DomPDF compatibility
    $tempDir = storage_path('app/temp/pdf-images');
    $localPath = $tempDir . '/logo_' . $file->id . '.' . $extension;
    
    // Download and cache image locally
    $imageData = file_get_contents($file->file_url);
    file_put_contents($localPath, $imageData);
    
    return $localPath;
}
```

### Proposal Assembly Service

The `ProposalAssemblyService` handles the complex process of building complete proposal HTML from templates, data, and branding.

#### Key Features

- **Template Processing**: Assembles sections from proposal templates
- **Variable Replacement**: Dynamic content substitution using `{{variable}}` syntax
- **Branding Integration**: Applies colors, fonts, and company information
- **Header Generation**: Creates professional headers with company details
- **CSS Optimization**: Optimized styling for PDF rendering

#### Header Configuration

```php
// Header configuration options
$headerConfig = [
    'enabled' => true,
    'show_phone' => true,
    'show_email' => true,
    'show_website' => true,
    'show_address' => false,
    'show_abn' => false,
];

// Headers are automatically generated on every page except cover page
$proposalData = $proposalService->assembleProposal([
    'template_id' => 6,
    'branding_id' => 1,
    'proposal_data' => $data,
    'header_config' => $headerConfig,
]);
```

### PDF Controller Enhancements

The `PDFController` has been enhanced with advanced proposal generation capabilities:

#### DomPDF Page Script Integration

```php
// Page script for headers on every page
$pageScript = '
if ($PAGE_NUM > 1) {
    // Draw header background
    $canvas->rectangle(20, 20, 555, 60, array(0.9, 0.9, 0.9), 2);
    $canvas->line(20, 80, 575, 80, array(0.2, 0.4, 0.8), 2);
    
    // Company name
    $font_bold = $fontMetrics->getFont("Arial", "bold");
    $canvas->text(30, 45, "' . addslashes($companyName) . '", $font_bold, 16, array(0.2, 0.4, 0.8));
    
    // Contact information
    $font_regular = $fontMetrics->getFont("Arial", "normal");
    $canvas->text(30, 65, "' . addslashes($headerText) . '", $font_regular, 10, array(0.3, 0.3, 0.3));
    
    // Page number
    $canvas->text(500, 45, "Page $PAGE_NUM", $font_regular, 12, array(0.4, 0.4, 0.4));
}';

$pdf->getDomPDF()->getCanvas()->page_script($pageScript);
```

#### Enhanced DomPDF Options

```php
$options = [
    'isHtml5ParserEnabled' => true,
    'isRemoteEnabled' => true,
    'isPhpEnabled' => true,
    'defaultFont' => 'sans-serif',
    'dpi' => 150,
    'enable_remote' => true,
    'enable_font_subsetting' => true,
    'enable_css_float' => true,
];
```

### Recent Enhancements (2025)

#### ProposalAssemblyService Improvements

- **Dynamic Section Titles**: Sections now use configurable titles from templates instead of hardcoded values
- **Professional Page Margins**: Consistent 40px/50px margins for all sections except cover page
- **Enhanced Table of Contents**: Dynamic title support with robust string handling for PDF compatibility
- **Branding Color Integration**: Automatic application of branding profile colors (H1=primary, H2=secondary, H3=accent)
- **PDF Layout Optimization**: Fixed text wrapping, cover page styling, and proper content flow

#### Technical Improvements

- **String Handling**: Robust handling of section titles with proper trimming and fallback logic
- **PDF Generation**: Enhanced margin system with cover page preservation
- **Content Assembly**: Improved variable replacement and template processing
- **Error Prevention**: Safeguards against blank page generation during PDF creation

### Styling Optimizations

The proposal system includes optimized CSS for PDF rendering:

#### Font Size Optimizations

```css
/* Optimized font sizes for better space utilization */
h1 { font-size: 24px; color: #2563eb; }
h2 { font-size: 20px; color: #64748b; /* Secondary color */ }
h3 { font-size: 18px; color: #10b981; /* Accent color */ }
p, li { font-size: 14px; line-height: 1.5; }

/* Professional margin system */
@page {
    margin: 0; /* Cover page has no margins */
}

.acceptance-section, 
.pricing-section, 
.terms-conditions-section, 
.change-log-section, 
.overview-section, 
.payment-terms-section, 
.agreement-signature-section, 
.content-section, 
.terms-section {
    margin: 40px 50px; /* Professional spacing for all sections except cover */
}

.omnia-cover-page {
    margin: 0 !important;
    padding: 0 !important; /* Preserve cover page full-page design */
}

/* Header-specific styling */
.proposal-header {
    width: 100%;
    padding: 10px;
    border: 2px solid #2563eb;
    background: #f9f9f9;
}

.proposal-header-content .company-name {
    font-size: 16px;
    font-weight: bold;
    color: #2563eb;
}

.proposal-header-content .company-info {
    font-size: 10px;
    color: #333;
    line-height: 1.3;
}
```

### Frontend Integration

The system includes React components for managing branding profiles:

#### BrandingProfileCompanyInfo Component

```javascript
// Enhanced company information editor
const BrandingProfileCompanyInfo = ({ brandingProfile, onSave, onCancel }) => {
    const [companyInfo, setCompanyInfo] = useState({
        address: '',
        website: '',
        phone: '',
        email: '',
        abn: '',
        ...brandingProfile?.company_info || {}
    });

    const handleSave = async () => {
        const response = await fetch(`/ajax/branding-profiles/${brandingProfile.id}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ...brandingProfile,
                company_info: companyInfo
            })
        });
        // Handle response...
    };

    // Render form fields for all company information
};
```

### Database Migrations

The proposal system includes comprehensive database support:

#### Branding Profiles Table

```php
Schema::create('branding_profiles', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->string('company_name');
    $table->string('logo_url')->nullable();
    $table->json('colors')->nullable();
    $table->json('fonts')->nullable();
    $table->json('company_info')->nullable(); // Enhanced with email support
    $table->boolean('is_default')->default(false);
    $table->timestamps();
    $table->softDeletes();
});
```

#### Proposal Templates Table

```php
Schema::create('proposal_templates', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->text('description')->nullable();
    $table->unsignedBigInteger('branding_profile_id')->nullable();
    $table->json('styling')->nullable(); // Includes header configuration
    $table->timestamps();
    $table->softDeletes();
    
    $table->foreign('branding_profile_id')
          ->references('id')
          ->on('branding_profiles')
          ->onDelete('set null');
});
```

### Configuration Options

```php
// In config/visns-packages.php
'proposal' => [
    'features' => [
        'enable_proposal_mode' => true,
        'enable_template_builder' => true,
        'enable_branding_profiles' => true,
        'enable_dynamic_variables' => true,
    ],
    'templates' => [
        'default_template_name' => 'Default Business Proposal',
        'auto_generate_toc' => true,
        'variable_prefix' => '{{',
        'variable_suffix' => '}}',
    ],
    'pdf' => [
        'default_paper' => 'a4',
        'default_orientation' => 'portrait',
        'default_margins' => '40px',
        'enable_page_numbers' => true,
    ],
    'branding' => [
        'logo_max_size' => '2MB',
        'logo_allowed_types' => ['jpg', 'jpeg', 'png', 'svg'],
        'default_colors' => [
            'primary' => '#2563eb',
            'secondary' => '#64748b', 
            'accent' => '#059669',
        ],
    ],
    'sections' => [
        'allow_custom_sections' => true,
        'required_sections' => ['cover_page', 'toc', 'overview', 'quote_items'],
        'static_sections' => ['terms_conditions', 'agreement_signature'],
    ],
],
```

### API Endpoints

The proposal system provides comprehensive API endpoints:

```php
// Branding Profiles
GET    /ajax/branding-profiles                     // List profiles
POST   /ajax/branding-profiles                     // Create profile
GET    /ajax/branding-profiles/{id}                // Get profile
PUT    /ajax/branding-profiles/{id}                // Update profile
DELETE /ajax/branding-profiles/{id}                // Delete profile
POST   /ajax/branding-profiles/table               // Table data
POST   /ajax/branding-profiles/dropdown            // Dropdown data
GET    /ajax/branding-profiles/{id}/css            // Get CSS
POST   /ajax/branding-profiles/{id}/upload-logo    // Upload logo

// Proposal Templates
GET    /ajax/proposal-templates                    // List templates
POST   /ajax/proposal-templates                    // Create template
GET    /ajax/proposal-templates/{id}               // Get template
PUT    /ajax/proposal-templates/{id}               // Update template
DELETE /ajax/proposal-templates/{id}               // Delete template
POST   /ajax/proposal-templates/{id}/preview       // Preview template
POST   /ajax/proposal-templates/{id}/duplicate     // Duplicate template

// PDF Generation
POST   /ajax/pdf/generate-proposal                 // Generate proposal PDF
POST   /ajax/pdf/preview-proposal                  // Preview proposal HTML
```

### Development Commands

```bash
# Install Chromium for Spatie PDF generation (recommended)
php artisan visns:install-chromium

# Seed default proposal templates
php artisan db:seed --class="Visnsstudio\VisnsPackages\Database\Seeders\DefaultProposalTemplateSeeder"

# Publish proposal migrations and seeders
php artisan vendor:publish --tag=visns-packages-migrations
php artisan vendor:publish --tag=visns-packages-seeders

# Run migrations to create proposal tables
php artisan migrate
```

This comprehensive proposal system provides everything needed for professional document generation with full branding integration and advanced header functionality.

## Dynamic Controller

The package includes a `DynamicController` that provides a flexible way to interact with any model in your application. It automatically determines the model based on the URL path and provides standard CRUD operations and filtering capabilities.

## Intelligent Relationship Sorting

The package includes a powerful `HasRelationshipSorting` trait that enables sorting by related model fields and JSON data without breaking eager loading performance. This trait should be added to all models that need advanced sorting capabilities.

### Using the HasRelationshipSorting Trait

Add the trait to your models:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Visnsstudio\VisnsPackages\Traits\HasRelationshipSorting;

class User extends Model
{
    use HasRelationshipSorting;
    
    // Your model code here...
}
```

### Relationship Sorting

Sort by related model fields using dot notation:

```bash
# Sort users by their profile name
GET /ajax/users/table?orderBy=profile.name&order=asc

# Sort orders by customer company name
GET /ajax/orders/table?orderBy=customer.company&order=desc

# Sort posts by author's last name
GET /ajax/posts/table?orderBy=author.last_name&order=asc
```

### JSON Field Sorting

Sort by data within JSON columns:

```bash
# Sort by a specific key in a JSON field
GET /ajax/users/table?orderBy=settings.theme&order=asc

# Sort by nested JSON data
GET /ajax/products/table?orderBy=metadata.specifications.weight&order=desc
```

### Supported Relationship Types

The trait supports all Laravel relationship types:

- **BelongsTo**: `user.profile.name`
- **HasOne**: `order.shipping_address.city`
- **HasMany**: `category.products.count` (aggregated)
- **BelongsToMany**: `user.roles.name` (through pivot)

### Implementation Details

The trait uses subqueries instead of joins to maintain performance:

- Preserves eager loading functionality
- Prevents duplicate rows from joins
- Optimized for large datasets
- Supports complex relationship chains

### Model Requirements

Models using this trait should implement:

1. **Relationship methods**: Standard Laravel relationships
2. **JSON field detection**: Automatic detection of JSON columns
3. **Fallback handling**: Graceful fallback to standard sorting

Example model with relationship:

```php
class User extends Model
{
    use HasRelationshipSorting;
    
    protected $casts = [
        'settings' => 'array', // JSON field
        'metadata' => 'array', // JSON field
    ];
    
    public function profile()
    {
        return $this->hasOne(Profile::class);
    }
    
    public function orders()
    {
        return $this->hasMany(Order::class);
    }
    
    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }
}
```

### Automatic Model Update Command

The package includes an Artisan command that automatically discovers and updates all models in your project to use the `HasRelationshipSorting` trait:

```bash
# Update all models automatically
php artisan visns:update-models-sorting

# Preview changes without applying them (recommended first run)
php artisan visns:update-models-sorting --dry-run

# Create backup files before modifying
php artisan visns:update-models-sorting --backup

# Skip confirmation prompts
php artisan visns:update-models-sorting --force

# Custom model path and namespace
php artisan visns:update-models-sorting --path=app/Models --namespace=App\\Models
```

### Command Usage Guide

**Basic Usage:**
```bash
# Step 1: Always preview changes first (recommended)
php artisan visns:update-models-sorting --dry-run

# Step 2: Apply changes with backup (safest option)
php artisan visns:update-models-sorting --backup

# Alternative: Apply changes without backup (if you have version control)
php artisan visns:update-models-sorting
```

**Advanced Options:**
```bash
# Skip confirmation prompts (useful for automation)
php artisan visns:update-models-sorting --force

# Custom model location (if not using standard app/Models)
php artisan visns:update-models-sorting --path=src/Models --namespace=MyApp\\Models

# Combine options for CI/CD environments
php artisan visns:update-models-sorting --dry-run --path=app/Models --namespace=App\\Models
```

**Integration Workflow for New Projects:**
```bash
# Standard installation process
composer require visnsstudio/visns-packages
php artisan vendor:publish --tag=visns-packages-migrations
php artisan migrate

# Add relationship sorting to all models
php artisan visns:update-models-sorting --dry-run    # Preview changes
php artisan visns:update-models-sorting --backup     # Apply with backups
```

**Troubleshooting:**
If the command is not available after installation:
```bash
# Clear Laravel caches
php artisan cache:clear
php artisan config:clear
php artisan route:clear

# Refresh Composer autoloader
composer dump-autoload

# Verify package installation
composer show visnsstudio/visns-packages
```

**What the command does:**

1. **Model Discovery**: Automatically finds all Eloquent models in your project
2. **Trait Integration**: Adds the `HasRelationshipSorting` trait import and usage
3. **Legacy Cleanup**: Removes old basic `scopeCustomOrder` methods that conflict with the trait
4. **Safe Updates**: Creates backups and provides dry-run mode for safety
5. **Smart Detection**: Only updates models that actually need changes

**Example output:**

```
🔍 Discovering models in your project...
Found 25 models:
  - App\Models\User (app/Models/User.php)
  - App\Models\Order (app/Models/Order.php)
  - App\Models\Product (app/Models/Product.php)
  ...

📝 Models that need updating:
  - App\Models\User (needs trait import, needs trait usage)
  - App\Models\Order (has old scopeCustomOrder method)
  - App\Models\Product (needs trait import, needs trait usage, has old scopeCustomOrder method)

🚀 Updating models...
  ✅ Updated App\Models\User
  ✅ Updated App\Models\Order
  ✅ Updated App\Models\Product

📊 Summary:
  ✅ Successfully updated: 15
  🎉 Models have been updated to use HasRelationshipSorting trait!
```

This command is perfect for integrating the relationship sorting functionality into existing projects without manual file modifications.

### Search Integration

The Dynamic Controller supports advanced search functionality with automatic Meilisearch integration when available.

#### Meilisearch Support

The Dynamic Controller will automatically use Meilisearch for searching when:
1. Laravel Scout is installed and configured
2. The Scout driver is set to 'meilisearch'
3. The model uses the `Laravel\Scout\Searchable` trait
4. The Meilisearch server is healthy and accessible

If any of these conditions are not met, the controller will gracefully fall back to the default database search using the model's `customSearch` scope.

#### Configuring Meilisearch

To enable Meilisearch for your models:

1. Install Laravel Scout and Meilisearch:
```bash
composer require laravel/scout meilisearch/meilisearch-php
```

2. Configure Scout in your `.env`:
```env
SCOUT_DRIVER=meilisearch
MEILISEARCH_HOST=http://localhost:7700
MEILISEARCH_KEY=your-master-key
```

3. Add the `Searchable` trait to your model:
```php
use Laravel\Scout\Searchable;

class Product extends Model
{
    use Searchable;
    
    // Define searchable fields
    public function toSearchableArray()
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'sku' => $this->sku,
        ];
    }
}
```

4. Index your existing data:
```bash
php artisan scout:import "App\Models\Product"
```

#### Disabling Meilisearch

You can force disable Meilisearch integration by setting the configuration option:

```php
// In config/visns-packages.php
'search' => [
    'force_disable_meilisearch' => true,
],
```

Or via environment variable:
```env
VISNS_DISABLE_MEILISEARCH=true
```

#### Meilisearch Management Commands

The package includes three helpful Artisan commands for managing and debugging Meilisearch:

**Configure Meilisearch Index Settings**
```bash
# Show current configuration for all indexes
php artisan meilisearch:configure --show

# Apply configuration from config/scout.php to all indexes
php artisan meilisearch:configure --apply

# Configure only a specific model's index
php artisan meilisearch:configure --apply --model=User
```

**Debug Meilisearch Connection and Indexes**
```bash
# Auto-discover and debug searchable models
php artisan meilisearch:debug

# Debug a specific model
php artisan meilisearch:debug --model=Customer
```

**Test Meilisearch Search Functionality**
```bash
# Test search with default User model
php artisan meilisearch:test "search query"

# Test search on specific model
php artisan meilisearch:test "John" --model=Customer

# Test search with filters and custom limit
php artisan meilisearch:test "active" --filters="status = active" --limit=20
```

**Sync Models with Meilisearch**
```bash
# Sync all searchable models
php artisan meilisearch:sync

# Sync specific model
php artisan meilisearch:sync --model=Customer

# Flush index before syncing (removes all existing data)
php artisan meilisearch:sync --flush

# Sync with custom batch size
php artisan meilisearch:sync --chunk=50

# Skip confirmation prompt
php artisan meilisearch:sync --force

# Sync models from custom namespace or path
php artisan meilisearch:sync --namespace="MyPackage\Models"
php artisan meilisearch:sync --path="/path/to/models"
```

These commands are particularly useful during development and deployment to ensure your Meilisearch integration is working correctly and to troubleshoot search issues.

#### Search Usage

Search functionality works automatically with the table and dropdown endpoints:

```javascript
// Search in table view
fetch('/ajax/products/table?search=laptop')

// Search in dropdown with async loading
fetch('/ajax/products/dropdown', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
        where: [
            { id: 'async', value: 'laptop' }
        ]
    })
})
```

The search will use Meilisearch if available, providing:
- Full-text search capabilities
- Typo tolerance
- Faster search performance for large datasets
- Relevance-based ranking

If Meilisearch is not available or fails, the search will automatically fall back to SQL LIKE queries using the model's `customSearch` scope.

#### Fast Timeout and Fallback

The package includes optimized timeout handling for Meilisearch to ensure fast response times when the search server is unavailable:

**Health Check Optimization:**
- Health checks use a 2-second timeout instead of default HTTP timeout (60+ seconds)
- Health status is cached for 10 seconds to reduce repeated checks
- Immediate fallback to database search when Meilisearch is detected as unhealthy

**Search Operation Timeout:**
- Search operations have a 3-second timeout to prevent long waits
- Quick detection of server unavailability triggers immediate fallback
- Total timeout reduced from ~60 seconds to ~5 seconds maximum

**Benefits:**
- Faster response times when Meilisearch server is down or slow
- Seamless user experience with automatic database fallback
- No impact on performance when Meilisearch is working correctly

### Basic Usage

The `DynamicController` is accessed through URLs like:

```
/ajax/{model_name}/{action}
```

For example:

-   `/ajax/users/table` - Get a paginated list of users
-   `/ajax/products/dropdown` - Get products for a dropdown list
-   `/ajax/orders/show/123` - Get a specific order by ID
-   `/ajax/users/merge` - Merge two user models

### Available Actions

The `DynamicController` provides the following actions:

-   `/ajax/{model}/table` - Get a paginated list
-   `/ajax/{model}/list` - Get a non-paginated list
-   `/ajax/{model}/dropdown` - Get data for dropdown lists
-   `/ajax/{model}/dropdownWithGroups` - Get dropdown data with parent-child grouping
-   `/ajax/{model}/show/{id}` - Get a specific record
-   `/ajax/{model}/store` - Create a new record (POST)
-   `/ajax/{model}/update/{id}` - Update an existing record (PUT)
-   `/ajax/{model}/destroy/{id}` - Delete a record (DELETE)
-   `/ajax/{model}/clone/{id}` - Clone a record
-   `/ajax/{model}/merge` - Merge two models (POST)
-   `/ajax/{model}/sort_list` - Get sortable list
-   `/ajax/{model}/sort_update` - Update sort order (POST)
-   `/ajax/{model}/template_sort/{id}` - Sort template details (POST)
-   `/ajax/{model}/gallery/{id}` - Update gallery images (POST)

### Filtering

The `DynamicController` supports advanced filtering through the `where` parameter:

```

/ajax/users/table?where[0][id]=name&where[0][value]=John&where[0][operator]=contains

```

This will filter users where the name contains "John".

#### Available Filter Operators

-   `=` (default) - Exact match
-   `contains` - Contains the value (like %value%)
-   `not_contains` - Does not contain the value
-   `gt` - Greater than
-   `gte` - Greater than or equal to
-   `lt` - Less than
-   `lte` - Less than or equal to
-   `inlist` - Value is in a list
-   `notinlist` - Value is not in a list
-   `inrange` - Value is in a range
-   `is_null` - Field is null

#### OR Conditions with orKey

You can create OR conditions in your filters using the `orKey` parameter:

```

/ajax/users/table?where[0][id]=name&where[0][value]=John&where[0][orKey]=email

```

This will filter users where `name = 'John' OR email = 'John'`.

#### Relationship Filtering with whereHas

You can filter based on relationships using the `whereHas` parameter:

```

/ajax/users/table?where[0][id]=name&where[0][value]=John&where[0][whereHas]=posts

```

This will filter users who have posts AND whose name is "John".

#### Combining OR Conditions with Relationships

You can combine `orKey` and `whereHas` to create complex filters:

```
/ajax/users/table?where[0][id]=name&where[0][value]=John&where[0][orKey]=email&where[0][whereHas]=posts
```

This will filter users who have posts AND (`name = 'John' OR email = 'John'`).

### Model Merging

The `DynamicController` provides a powerful model merging functionality that allows you to combine attributes and relationships from two models. This is useful for consolidating duplicate records, creating templates, or migrating data.

#### Basic Merge

To merge two models, send a POST request to:

```
/ajax/{model_name}/merge
```

With the following parameters:

```json
{
    "target_id": 1,
    "source_id": 2
}
```

This will merge the attributes from the source model (ID 2) into the target model (ID 1). The target model will be updated in the database, while the source model remains unchanged.

#### Advanced Merge Options

You can customize the merge behavior with additional parameters:

```json
{
    "target_id": 1,
    "source_id": 2,
    "relationships": ["profile", "roles"],
    "attributes": ["name", "email", "settings"],
    "exclude": ["id", "created_at", "updated_at", "deleted_at"],
    "overwriteWithNull": false,
    "mergeTimestamps": false
}
```

-   `relationships`: Array of relationship names to merge
-   `attributes`: Array of specific attributes to merge (if empty, all attributes are merged)
-   `exclude`: Array of attributes to exclude from merging
-   `overwriteWithNull`: Whether to overwrite non-null values with null values (default: false)
-   `mergeTimestamps`: Whether to merge timestamp fields (default: false)
-   `prioritizeSource`: Whether to prioritize source model attributes over target (default: false)

#### Relationship Handling

The merge function handles different types of relationships:

-   **HasOne/BelongsTo**: The related model is cloned and attached to the target model
-   **HasMany/BelongsToMany**: Each related model is cloned and attached to the target model

#### API Access

The merge functionality is also available via the API:

```
POST /api/{model_name}/merge
```

This endpoint requires authentication with a valid API token.

### Advanced Features

#### Nested Object Support

The Dynamic Controller supports creating and updating related models through nested objects in your request data:

```javascript
// Create a user with a profile
fetch('/ajax/users/store', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
        name: 'John Doe',
        email: 'john@example.com',
        profile: {
            bio: 'Software Developer',
            website: 'https://example.com'
        }
    })
});
```

#### File Upload Handling

The controller automatically handles file uploads for models with polymorphic file relationships:

```javascript
const formData = new FormData();
formData.append('name', 'Product Name');
formData.append('images[]', file1);
formData.append('images[]', file2);

fetch('/ajax/products/store', {
    method: 'POST',
    body: formData
});
```

#### Sort Order Management

Update the sort order of multiple models:

```javascript
fetch('/ajax/products/sort_update', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
        sort_order: [3, 1, 4, 2] // New order for product IDs
    })
});
```

#### Model Cloning

Clone an existing model:

```javascript
fetch('/ajax/products/clone/123', {
    method: 'GET'
});
// Creates a new product with "(Clone)" appended to the name
```

## Dynamic JSON Controller

The package includes a `DynamicJsonController` that allows you to manage JSON data stored within model fields. This is useful for managing arrays of structured data without creating separate database tables.

### JSON Data Management

The controller works with models that have JSON/array fields and provides CRUD operations for the data within those fields.

### Available JSON Actions

-   `/ajax/{model_name}/json/{field}/sort_list` - Get sortable list of JSON data
-   `/ajax/{model_name}/json/{field}/sort_update` - Update sort order
-   `/ajax/{model_name}/json/{field}/get/{json_id}` - Get specific JSON item
-   `/ajax/{model_name}/json/{field}/table` - Get paginated table of JSON data
-   `/ajax/{model_name}/json/{field}/store` - Add new JSON item
-   `/ajax/{model_name}/json/{field}/update/{json_id}` - Update JSON item
-   `/ajax/{model_name}/json/{field}/delete/{json_id}` - Delete JSON item

Example usage:

```javascript
// Add a new item to a JSON array field
fetch('/ajax/settings/json/menu_items/store', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
        model_id: 1,
        data: {
            title: 'New Menu Item',
            url: '/new-page',
            icon: 'home'
        }
    })
});
```

## Audit System

The package includes a comprehensive audit system that tracks all changes to your models using the Laravel Auditing package.

### Audit Logging

Models that use auditing will automatically track:
- Create, update, and delete events
- Old and new values for each change
- User who made the change
- IP address and user agent
- URL where the change was made

### Viewing Audit History

The `AuditController` provides methods to view audit history:

```javascript
// Get audit details for a specific audit record
fetch('/ajax/audits/123')
    .then(response => response.json())
    .then(audit => {
        console.log(audit.event); // created, updated, deleted
        console.log(audit.old_values);
        console.log(audit.new_values);
        console.log(audit.user);
    });

// Get paginated audit table
fetch('/ajax/audits/table', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
        page: 1,
        per_page: 20,
        where: [
            { id: 'auditable_type', value: 'App\\Models\\User' },
            { id: 'event', value: 'updated' }
        ]
    })
});
```

## Middleware

### AcceptJson Middleware

The package includes an `AcceptJson` middleware that automatically sets the `Accept: application/json` header for all incoming requests. This ensures consistent JSON responses from your API endpoints.

The middleware is automatically registered with the alias `accept-json` and is applied to all package API routes.

## Exception Handling

### JsonValidationException

The package provides a custom `JsonValidationException` that formats validation errors in a consistent JSON structure:

```php
use Visnsstudio\VisnsPackages\Exceptions\JsonValidationException;

// In your controller
$validator = Validator::make($request->all(), [
    'email' => 'required|email',
    'name' => 'required|string'
]);

if ($validator->fails()) {
    throw new JsonValidationException($validator);
}
```

This returns a properly formatted JSON response:

```json
{
    "message": "The given data was invalid.",
    "errors": {
        "email": ["The email field is required."],
        "name": ["The name field is required."]
    }
}
```

## Configuration

### Environment Variables

The package works with your existing Laravel configuration. Key environment variables used:

-   `APP_URL` - For generating URLs
-   `FRONT_END_URL` - For frontend redirects
-   `MAIL_FROM_ADDRESS` - For sending emails
-   `ALLOW_MULTIPLE_SESSIONS` - Controls multiple session behavior
-   `APP_NAME` - Used for the name in 2FA authenticator apps (can be overridden in config)
-   `VISNS_USER_MODEL` - Specify the User model class to use
-   `VISNS_COMPONENT_HEADER_STYLE_BACKGROUND` - Background color for component headers
-   `VISNS_COMPONENT_HEADER_STYLE_COLOR` - Text color for component headers
-   `VISNS_COMPONENT_SELECT_STYLE_HEIGHT` - Height for select components
-   `VISNS_COMPONENT_TINY_MCE_API_KEY` - TinyMCE API key for rich text editing
-   `VISNS_DISABLE_MEILISEARCH` - Force disable Meilisearch integration for search

### Package Configuration

The package provides a configuration file that can be published to your application:

```bash
php artisan vendor:publish --tag=visns-packages-config
```

This will create a `config/visns-packages.php` file with the following options:

```php
return [
    // Whether to automatically register the package routes
    'register_routes' => true,

    // The middleware to apply to the package routes
    'routes_middleware' => ['web'],

    // The middleware to apply to the report builder routes
    // (ajax/reportBuilder/*). These endpoints expose the database schema and
    // execute SELECT queries built from the request payload, so they are
    // registered separately from the routes above and must always require
    // authentication. Every authenticated user may use the report builder -
    // there is no extra permission on top. Apps on a non-default guard should
    // override this, e.g. ['web', 'auth:admin'].
    'report_builder_middleware' => ['web', 'auth'],

    // The semantic model behind report definition v2: the business-language
    // entities/fields/relations the report wizard offers, mapped onto tables
    // and columns. The registry is the allowlist - a column that is not
    // published here cannot be reported on. Empty by default; see
    // docs/report-semantics.md for the full schema and the endpoint contract.
    'report_semantics' => [
        'connection' => null,
        'registrar' => null,
        'entities' => [],
    ],

    // The prefix to apply to all package routes (leave empty for no prefix)
    'routes_prefix' => '',

    // The middleware to apply to the package API routes
    'api_middleware' => ['api', 'accept-json'],

    // The prefix to apply to all package API routes (default is 'api')
    'api_prefix' => 'api',

    // The User model class to be used by the package
    'user_model' => env('VISNS_USER_MODEL', 'App\\Models\\User'),

    // The name that appears in authenticator apps for 2FA
    '2fa_app_name' => env('APP_NAME', 'Your App Name'),

    // Additional relations to load with the User model
    'user_additional_loadable_relations' => [],

    // Dynamic relationships for the User model
    'user_dynamic_relationships' => [
        // Example:
        // 'profile' => [
        //     'type' => 'hasOne',
        //     'model' => 'App\\Models\\Profile',
        //     'foreign_key' => 'user_id',
        //     'local_key' => 'id',
        // ],
    ],

    // Search configuration
    'search' => [
        // Force disable Meilisearch integration
        'force_disable_meilisearch' => env('VISNS_DISABLE_MEILISEARCH', false),
    ],
];
```

### Automatic Route Registration

By default, the package automatically registers the following routes:

#### Authentication Routes

```php
// Login routes
Route::post('/login/authenticate', [AuthController::class, 'authenticate']);
Route::post('/login/two-factor-challenge', [
    AuthController::class,
    'twoFactorAuthenticate',
]);

// Password routes
Route::post('/password/forgot', [AuthController::class, 'forgot']);
Route::post('/password/reset', [AuthController::class, 'reset']);

// Logout route
Route::get('/logout', [AuthController::class, 'logout']);
```

#### User Routes

```php
// User notification routes
Route::post('/ajax/user/notifications/table', [
    UserController::class,
    'notificationTable',
]);
Route::post('/ajax/user/notifications', [
    UserController::class,
    'notifications',
]);
Route::post('/ajax/user/notification/markasread', [
    UserController::class,
    'markAsRead',
]);
Route::get('/ajax/user/profile', [UserController::class, 'profile']);

// Two-factor authentication management routes
Route::post('/ajax/user/two-factor-auth/enable', [
    UserController::class,
    'enableTwoFactorAuth',
]);
Route::post('/ajax/user/two-factor-auth/confirm', [
    UserController::class,
    'confirmTwoFactorAuth',
]);
Route::post('/ajax/user/two-factor-auth/disable', [
    UserController::class,
    'disableTwoFactorAuth',
]);
Route::post('/ajax/user/two-factor-auth/recovery-codes', [
    UserController::class,
    'regenerateRecoveryCodes',
]);
Route::get('/ajax/user/two-factor-auth', [
    UserController::class,
    'getTwoFactorStatus',
]);
```

#### File Management Routes

```php
// File management routes
Route::get('/ajax/files/{id}', [FileController::class, 'show']);
Route::put('/ajax/files/{id}', [FileController::class, 'update']);
Route::post('/ajax/files/delete', [FileController::class, 'delete']);
Route::get('/ajax/files/download/{id}/{folder?}', [
    FileController::class,
    'download',
]);
Route::get('/ajax/files/downloadContent/{id}', [
    FileController::class,
    'downloadContent',
]);
Route::post('/ajax/files/sort_update', [FileController::class, 'sort_update']);
```

#### Permission Management Routes

```php
// Permission management routes
Route::get('/ajax/permissions', [PermissionController::class, 'index']);
Route::post('/ajax/permissions', [PermissionController::class, 'store']);
Route::get('/ajax/permissions/{id}', [PermissionController::class, 'show']);
Route::put('/ajax/permissions/{id}', [PermissionController::class, 'update']);
Route::delete('/ajax/permissions/{id}', [
    PermissionController::class,
    'destroy',
]);
Route::post('/ajax/permissions/table', [PermissionController::class, 'table']);
Route::post('/ajax/permissions/dropdown', [
    PermissionController::class,
    'dropdown',
]);
```

#### Role Management Routes

```php
// Role management routes
Route::get('/ajax/roles', [RoleController::class, 'index']);
Route::post('/ajax/roles', [RoleController::class, 'store']);
Route::get('/ajax/roles/{id}', [RoleController::class, 'show']);
Route::put('/ajax/roles/{id}', [RoleController::class, 'update']);
Route::delete('/ajax/roles/{id}', [RoleController::class, 'destroy']);
Route::post('/ajax/roles/table', [RoleController::class, 'table']);
Route::post('/ajax/roles/dropdown', [RoleController::class, 'dropdown']);
```

#### Audit Routes

```php
// Audit routes
Route::get('/ajax/audits/{id}', [AuditController::class, 'show']);
Route::post('/ajax/audits/table', [AuditController::class, 'table']);
```

#### Report Builder Routes

```php
// Report Builder routes
Route::prefix('ajax')
    ->controller(ReportBuilderController::class)
    ->group(function () {
        // Database schema exploration
        Route::post('/reportBuilder/getTables', 'getTables');
        Route::post('/reportBuilder/getTableColumns', 'getTableColumns');
        Route::post(
            '/reportBuilder/getAllTablesAndColumns',
            'getAllTablesAndColumns'
        );
        Route::post(
            '/reportBuilder/getTableRelationships',
            'getTableRelationships'
        );
        Route::post('/reportBuilder/getColumnTypeInfo', 'getColumnTypeInfo');
        Route::post('/reportBuilder/getSuggestedJoins', 'getSuggestedJoins');
        Route::post('/reportBuilder/getTablesSimple', 'getTablesSimple');
        Route::post('/reportBuilder/getJsonFieldKeys', 'getJsonFieldKeys');

        // Report management
        Route::get('/reportBuilder/reports', 'getReports');
        Route::get('/reportBuilder/reports/{id}', 'getReport');
        Route::post('/reportBuilder/reports', 'saveReport');
        Route::put('/reportBuilder/reports/{id}', 'updateReport');
        Route::delete('/reportBuilder/reports/{id}', 'deleteReport');

        // Execute report query
        Route::post('/reportBuilder/execute', 'executeQuery');

        // Export report
        Route::post('/reportBuilder/export', 'exportReport');
    });
```

#### PDF Generation Routes

```php
// PDF Generation routes
Route::prefix('ajax/pdf')
    ->controller(PDFController::class)
    ->group(function () {
        Route::post('/generate', 'generatePDF');
        Route::post('/generate-from-html', 'generatePDFFromHTML');
        Route::post('/generate-custom', 'generateCustomPDF');
        Route::post('/generate-quote', 'generateQuotePDF');
        Route::post('/generate-proposal', 'generateProposalPDF');
        Route::post('/generate-proposal-spatie', 'generateProposalPDFSpatie'); // New Spatie endpoint
        Route::post('/preview-proposal', 'previewProposalHTML');
    });

// PDF API routes
Route::prefix('api/pdf')
    ->controller(PDFController::class)
    ->middleware('auth:sanctum')
    ->group(function () {
        Route::post('/generate', 'generatePDF');
        Route::post('/generate-from-html', 'generatePDFFromHTML');
        Route::post('/generate-custom', 'generateCustomPDF');
        Route::post('/generate-quote', 'generateQuotePDF');
        Route::post('/generate-proposal', 'generateProposalPDF');
        Route::post('/generate-proposal-spatie', 'generateProposalPDFSpatie'); // New Spatie endpoint
        Route::post('/preview-proposal', 'previewProposalHTML');
    });
```

#### Model Merge Routes

```php
// Dynamic model merge route
Route::post(
    'ajax/{model}/merge',
    'Visnsstudio\\VisnsPackages\\Controllers\\DynamicController@mergeModels'
);

// Dynamic model merge API route
Route::middleware('auth:sanctum')->post(
    'api/{model}/merge',
    'Visnsstudio\\VisnsPackages\\Controllers\\DynamicController@mergeModels'
);
```

#### Dynamic JSON Controller Routes

```php
// Dynamic JSON Controller routes
Route::prefix('ajax/{model}/json/{field}')
    ->controller(DynamicJsonController::class)
    ->group(function () {
        Route::get('/sort_list', 'jsonSortList');
        Route::post('/sort_update', 'jsonSortUpdate');
        Route::get('/get/{json_id}', 'jsonGet');
        Route::post('/table', 'jsonTable');
        Route::post('/store', 'jsonStore');
        Route::put('/update/{json_id}', 'jsonUpdate');
        Route::delete('/delete/{json_id}', 'jsonDelete');
    });
```

#### Social Authentication Routes

```php
// Socialite routes
Route::get('/auth/{provider}', [
    SocialiteController::class,
    'redirectToProvider',
]);
Route::get('/auth/{provider}/callback', [
    SocialiteController::class,
    'handleProviderCallback',
]);
```

#### API Routes

```php
// API Authentication routes
Route::post('/api/login', [AuthController::class, 'login_api']);
Route::post('/api/register', [AuthController::class, 'register']);
Route::post('/api/two-factor-challenge', [
    AuthController::class,
    'twoFactorAuthenticateApi',
]);
Route::post('/api/logout', [AuthController::class, 'logout_api']);

// API Socialite routes
Route::get('/api/auth/providers', [SocialiteController::class, 'getProviders']);
Route::get('/api/auth/status', [AuthController::class, 'status']);

// API User routes (require authentication)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/api/profile', [UserController::class, 'profile']);
});

// Dynamic model merge API route
Route::middleware('auth:sanctum')->post(
    '/api/{model}/merge',
    'Visnsstudio\\VisnsPackages\\Controllers\\DynamicController@mergeModels'
);
```

You can disable automatic route registration by setting `register_routes` to `false` in the configuration file, or customize the middleware and prefix applied to these routes.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
