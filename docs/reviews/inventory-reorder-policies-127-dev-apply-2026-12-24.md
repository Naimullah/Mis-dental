# Table 127 `inventory_reorder_policies`: applied to the dev database

The owner approved applying tables 125 and 127 together ("Apply both"), because 127 has a foreign key to `stock_locations`.

- Backup: `database/database.sqlite.before-tables-125-127-20261224_052019` (time in UTC), SHA-256 `80d91cff71305aa4c9fbcd3eb900151e000fd6f7a10d23795da14edaa78d4a58`; integrity ok, no foreign key errors.
- Applied only `2026_12_24_110000_create_stock_locations_table` and `2026_12_24_130000_create_inventory_reorder_policies_table` (batch 30). Table 126 (suppliers) stays pending.
- No permission change was pending, and none was granted by this step.
- After: integrity ok, no foreign key errors, both tables and their guards present and empty. No other row count changed apart from `migrations` (+2).

- On a copy first: 14 tests of `InventoryReorderPolicyTest` and `StockLocationTest` passed.
- At the time of applying, no inspection note or recorded owner acceptance for the table 127 build was found, and its code was not committed. This record is not an acceptance.
