# Disaster Ready Relief Distribution Update

ITE 18 Group 4 · Barangay Ampayon, Butuan City

This submission contains the source files changed for the Relief Distribution update. The base application is [Disaster Ready at commit ecee942](https://github.com/jhonleeemboy-ops/ITE-18/tree/ecee942).

- Record expiry dates per stock batch. Distributions use the earliest-expiring available batch first and exclude expired stock.
- Review relief coverage across all 23 puroks for an inclusive date range. Green indicates at least one recorded release in the selected range.
- View release counts by purok and quantities by item. Print the report or download it as CSV.
- Coverage uses a schematic layout. Geographic pins require verified purok locations.

## Run the update

1. Check out the base application at commit ecee942 and follow its README for setup.
2. Copy the changed files from this submission's backend and frontend folders into the matching paths in the base checkout.
3. In the backend folder, run php artisan migrate and optionally php artisan test.
4. Start the backend and frontend. Sign in as staff and open Relief Distribution.
