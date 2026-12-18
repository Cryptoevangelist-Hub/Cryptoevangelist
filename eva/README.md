# Eva: Crypto Evangelist Hub chat assistant (application folder)

This folder is the application. Upload it to `public_html/eva/` on the server.
Full documentation is in the project's `docs/` folder (start with `docs/02-installation-guide-cloudways.md`).

Quick facts
- Endpoint: `https://cryptoevangelist.ai/eva/chat.php`
- Private config (NOT in this folder): `/home/master/applications/YOUR_APP_FOLDER/eva-config.php`
- Database: import `database/schema.sql`, then `database/seed.sql`
- Tests (run locally, never deploy): `php tests/run_tests.php` -> expect `Passed: 148   Failed: 0`
- Delete `index.php` and `tests/` from the live server once everything works.
