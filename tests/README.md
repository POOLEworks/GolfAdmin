# Release checks

`php tests/scoring.php` checks the quota and 72-hole blind math. Run PHP lint on all PHP files. The GitHub Actions workflow runs these checks and a MySQL 8 fresh-install HTTP smoke test, using a disposable database and fictional players; it does not access a live golf database. Review the workflow result before publishing. In this packaging environment PHP/MySQL were unavailable, so the PHP runtime and MySQL smoke test remain to be executed in CI or staging.
