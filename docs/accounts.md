# Accounts

This page shows how to log in, create accounts and manage the shared fixes. A fix changes how the app grades a
question with a wrong bank answer. Each account has its own quizzes, statistics, weak questions and unseen questions.
All accounts share the questions and the fixes.

Each account also stores its selected certification and its roadmap marks. A new account starts with
"Architect - Foundations" (CCAR-F). To change it, see
[Select a certification](user-guide.md#select-a-certification).

## First login

The migrations create the account `admin` with the password `change-me-now`
(`App\Migrations\Version20261208113321::DEFAULT_PASSWORD`).

**WARNING: change this password before other people can reach the app.**

1. Open the app.
2. Log in as `admin` with the password `change-me-now`.
3. Set a new password on the **Change password** page.

Until you set a new password, every page of the `admin` account opens **Change password**.

## Sign-up

The login page has a **Create an account** link to `/register`. The rules for a new account:

- The user name has 3 to 32 characters: a-z, 0-9, ".", "_" and "-". The app stores it in lower case, so `Admin`
  and `admin` are one name.
- The password has 12 characters or more.

The environment variable `REGISTRATION_ENABLED` controls sign-up:

- `1` (the default): anyone who can open the app can create an account.
- `0`: `/register` answers 404, and the login page shows no sign-up link.

`deploy/site.env` has no key for it, so a deployed server keeps `1`. See [Configuration](install.md#configuration).

## Change password

1. Open the account menu in the header. It shows your user name (on a phone, its first letter).
2. Select **Change password**.
3. Enter the current password and the new password two times.
4. Select **Change the password**.

The account stays logged in, and its other sessions end. The new password has the same rules as at sign-up.

## Roles

- `ROLE_USER`: every account. The user sees each fix, but not the fix form.
- `ROLE_ADMIN`: only this role saves or removes a fix. The migration gives it to `admin`.

A fix grades the past answers of every user again. For this reason only an admin changes it. For the kinds of fix,
see [Fixes](user-guide.md#fixes).

## Export and import of fixes

The fixes are JSON data. Run these console commands on the computer that runs the app:

- `php bin/console app:fixes:export <file>`: write the fixes to a JSON file. Without a file (or with `-`), it
  writes to the standard output.
- `php bin/console app:fixes:import <file>`: read the fixes from a file that `app:fixes:export` wrote. Add
  `--dry-run` to count the changes without a write.

In production, the daily backup also writes a `fixes-*.json` file. See [Backups](deploy.md#backups).

The import rules:

- The import finds each question by its stable key and each answer by its text.
- It never removes a stored fix that the file does not hold.
- It keeps a stored fix that was saved after the entry in the file. Add `--overwrite-newer` to replace it.
- A fix of a question that changed in the bank since the export is stored as stale. It shows under
  **Needs review**.
- An answer text that matches no answer of the changed question goes into the note of the fix, when the note
  has room. The import reports each such text.
- A stale override that keeps no correct answer is stored as disputed.

## Rate limits

The app limits these forms:

- Login: 5 failed tries in 15 minutes for one user name and IP address.
- Sign-up: 5 posts in one hour from one IPv4 address or one IPv6 /64 network.
- Change password: 5 posts in 15 minutes for one account.
