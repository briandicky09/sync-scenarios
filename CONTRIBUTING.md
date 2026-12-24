# Contributing

Please use synthetic IDs and no live services. A useful report contains expected IDs, delivered pages, observed events and a minimal failing check.

Run `composer install`, `composer validate --strict`, `composer test` and `composer demo`. Write a regression test for the relevant stage. Keep the runtime framework-independent and update the English documentation first. Where behavior changes, check the offline demo as well.
