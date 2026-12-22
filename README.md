# Ant Research Portal

An ERP-authenticated research workspace for private team rooms, paper libraries, topic tags, and personal PDF annotations.

## What it does

- Authenticates through the GAPS ERP login API; ERP passwords are never stored locally.
- Allows users with an assigned ERP role to create private research rooms. Role-less ERP users can join rooms only through a room invitation.
- Restricts room discovery, paper search, PDF streaming, and downloads to active room members.
- Lets room owners and admins create one-time invitation codes, optionally bound to an ERP email.
- Organizes papers by room topic and tags, with room-scoped search for titles, abstracts, authors, keywords, journals, and tags.
- Provides a PDF reader with page navigation, zoom, text search, private notes, area highlights, and export of a marked-up copy.
- Keeps source PDFs unchanged. Notes and highlights are private to the user who created them.
- Supports an ERP superuser-only platform overview.

## Technology

- PHP 8.1+
- SQLite through PDO (`pdo_sqlite`)
- PHP cURL and Fileinfo extensions
- HTML, CSS, and JavaScript
- Apache/XAMPP or another PHP web server

## Setup

1. Configure the web server document root to the repository's `Frontend/` directory. Keep `app/`, `data/`, `storage/`, and `Backend/` outside the served document root.
2. Enable `pdo_sqlite`, `curl`, and `fileinfo` in PHP.
3. Start the web server and visit the site root. For local PHP development, run `php -S 127.0.0.1:8000 -t Frontend` from the repository root.
4. Sign in with a GAPS ERP account.

The SQLite database is initialized at `data/research_portal.sqlite`. Uploaded PDFs are stored under `storage/research/`. These directories are private application data and must remain outside the served document root; the included `.htaccess` files provide additional protection when using Apache. Do not run the built-in PHP server with the repository root as its document root, and configure equivalent deny rules if your deployment server serves the repository root. Ensure the web-server account can write to the private directories and use HTTPS in production.

The ERP login endpoint is `https://erp.gapsit.bd/api/auth/login`. The integration reads the stable identity and the `role`/`roles` values from the response, its `user` object, or the access-token claims. Any non-empty ERP role permits room creation; ordinary role names do not grant platform-admin access. Only an explicit ERP `is_superuser` claim or a `superuser`/`super_admin` role grants the platform overview. Confirm the ERP response shape against the deployed API before production; the project owner may provide its exact role-claim structure later.

The reader loads pinned PDF.js and pdf-lib browser packages from jsDelivr. The reader offers a protected source-PDF download if the reader library cannot load; annotated export requires the CDN to be reachable.

## Room and annotation behavior

- Every new room is private. Membership is granted by a valid invitation only.
- Invitation codes are one-use, expire after seven days, and may be restricted to a specific ERP email.
- Room members can upload papers, create room tags, and annotate papers. Team role checks still govern topic and invitation management.
- Each user sees and edits only their own annotations. Exported copies include visible highlights/note markers and an embedded JSON file containing that user's notes.

## Existing MySQL installation

`databse.sql` and the original MySQL handlers are legacy inputs, not used by the new application. The CLI-only `app/migrate_legacy.php` can copy legacy users, metadata, and PDFs into SQLite when `LEGACY_DB_HOST`, `LEGACY_DB_USER`, `LEGACY_DB_PASSWORD`, and `LEGACY_DB_NAME` are set.

Legacy users are deliberately marked unverified and cannot sign in with a local password. Their stable GAPS ERP identity mapping is not available in the old database, so do not treat a migration as production-ready until those users are explicitly mapped to their ERP identities and room membership is reviewed.

## Validation

Run:

```powershell
php tests/tenant_isolation_test.php
php tests/erp_identity_test.php
```

These checks cover cross-room isolation, immediate access revocation after membership removal, role-gated room creation, private annotations, and ERP identity parsing.
