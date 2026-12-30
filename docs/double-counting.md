# Double counting

Some switches send two flow records for the same traffic: one when it **enters** the switch and one when it **leaves**. If both are counted, the totals are up to twice too high.

For each switch, the plugin can count:

| Setting | Meaning |
| --- | --- |
| **All records** | Count everything. Right for switches that send one record. |
| **Leaving only** | Count only records without an input interface |
| **Entering only** | Count only records with an input interface |
| **Automatic** | The plugin decides, if automatic detection is on. Otherwise it counts all records. |

## Check one switch

Open **Akvorado → Diagnostics → Flow diagnostics** on the device and select **Check for double counting**. The plugin compares the traffic of the last hour with the SNMP counters:

![Double-counting check](screenshots/double-counting-check.png)

A setting is recommended only if the whole switch and at least 3 busy ports are within 90–110% of SNMP.

## Check all switches automatically

This is off by default. An administrator can try it first. A dry run saves nothing and also works while the feature is off. Run it in the LibreNMS directory as the `librenms` user:

~~~sh
php artisan akvorado:detect-double-counting --dry-run
php artisan akvorado:detect-double-counting --dry-run --device=42
~~~

To use it, turn on **Detect double counting automatically** in **Overview → Plugins → Akvorado — Settings**. It then runs every hour through the LibreNMS scheduler, so you need no extra cron entry.

### How it decides

1. Every hour, it looks at which records each switch sends. Only switches that send both kinds are checked further.
2. Those switches are compared with SNMP, up to 100 per hour. Quiet switches are measured over 24 hours.
3. A setting changes only after two checks about an hour apart give the same result.
4. Each switch is checked again after 7 days, or when its software version changes.

If a switch is too quiet to measure, the result of the same model is used, but only if at least 20 other switches with the same hardware and software version were measured and all agree.

### What keeps it safe

- A setting chosen by hand is never changed.
- An unclear result or a failed query changes nothing.
- If a switch stops sending the records that are counted, the plugin goes back to **All records**.
- Every change is written to the LibreNMS event log of the device.
- A switch that cannot be checked does not stop the others.

### Overview

**Akvorado → Double Counting** (administrators only) shows the result for every switch, the reason, and when the last run finished. You can change many switches at once.

![Double counting overview](screenshots/double-counting-overview.png)

### Load

In a simulation with 2,000 switches, it sent up to about 950 Akvorado queries per hour, and the first round took about a day.

With Akvorado 2.0.0, very quiet switches can stay unclear, because this version cannot report the number of flow records.
