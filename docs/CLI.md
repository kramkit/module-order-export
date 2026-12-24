# Order export CLI

Run commands from the Magento installation root as the Magento filesystem owner. Use `bin/magento kramkit:order-export --help` for the action list. JSON output can contain customer and order information. Handle it accordingly.

```sh
bin/magento kramkit:order-export profiles
bin/magento kramkit:order-export recipes
bin/magento kramkit:order-export fields
bin/magento kramkit:order-export fields order
bin/magento kramkit:order-export show 1
bin/magento kramkit:order-export validate 1
bin/magento kramkit:order-export preview 1
bin/magento kramkit:order-export audit 1
bin/magento kramkit:order-export import /path/to/profile.json
bin/magento kramkit:order-export queue 1
bin/magento kramkit:order-export queue 1 --orders=123,124
bin/magento kramkit:order-export queue 1 --orders=123,124 --include-delivered
bin/magento kramkit:order-export work
bin/magento kramkit:order-export health
bin/magento kramkit:order-export status
bin/magento kramkit:order-export status 1
bin/magento kramkit:order-export cleanup
```

`show` outputs a profile definition as JSON suitable for import. Import accepts a local JSON object up to 1 MiB, validates it and creates a new disabled profile with a local destination and no order actions. It preserves the source profile. Enable the new profile explicitly in the admin before queuing it. Recipes are starting definitions. Save one to create a profile.

`preview` returns up to ten mapped rows and may expose customer data. `audit` checks the full matching selection without creating a job, file or delivery baseline. It returns a nonzero exit code for blocking row errors. `queue` requires an enabled profile. Omit `--orders` to use the profile's selection rules. When supplied, it must contain 1–5,000 comma-separated positive order entity IDs. Add `--include-delivered` only with an explicit order selection to include previously delivered rows for that run. Other filters still apply. `work` processes a bounded number of steps. A run with order actions can span several steps. A trusted CLI operator can enqueue a profile that changes orders. Review its actions first. Inspect each run to confirm delivery. `status` lists up to 50 recent runs, optionally for one profile. `health` returns JSON counts for queued, processing, held and recently failed runs, plus the oldest queue age in seconds. Use it with monitoring software. It exits with a failure code if any run is held, an order action is paused, a file generation failure occurred in the past 24 hours or the oldest queued job has waited at least 900 seconds. A corrected failure stays in the rolling count until it ages out. `cleanup` removes expired archives and eligible old history under the module's retention rules.
