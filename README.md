# DEEP Works code samples

Small PHP and SQL samples by Noel Adams (DEEP Works). They are written as standalone examples of the kind of backend work I do: webhook handling, REST integrations and database migrations. They are not copied from any client or employer codebase.

Plain PHP 8.1+ with PDO, no framework and no Composer packages.

## What's here

| Folder | What it shows |
| --- | --- |
| webhook-handler/ | An order webhook handler. It checks an HMAC-SHA256 signature on the raw body, rejects old signed requests, ignores duplicate deliveries by event id, ignores events that arrive late and out of order, blocks status changes that don't make sense (for example cancelling an order that already shipped), and writes the status change and event log in one transaction. |
| feed-fetcher/ | A small JSON API client. It retries timeouts, 429 and 5xx responses with backoff, respects Retry-After, does not retry other 4xx errors, and checks that the response is JSON with the fields the caller expects. |
| migrations/ | A MariaDB migration that adds shipment tables and a status history table, safe to run twice, plus a few check queries to run afterwards. |
| tests/ | 17 tests covering the webhook handler and the API client, using SQLite in memory and a fake HTTP transport. |

## Run the tests

    php tests/run.php

Expected output ends with:

    17 passed, 0 failed

## Notes

- The webhook demo uses SQLite so it runs anywhere. The schema file notes the small change needed for MariaDB/MySQL (INSERT IGNORE instead of ON CONFLICT DO NOTHING).
- The signing secret in the tests is a dummy value. In real use it comes from the environment.
- Contact: developer@wearedeepworks.com
