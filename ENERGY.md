# Energy accounting proposal

## Choose one source per interval

1. Prefer a verified cumulative AC energy meter. Subtract consecutive valid readings after converting units to kWh. Record resets, wraps, replacements and source changes as boundaries. Never treat a negative difference as energy consumed.
2. If only AC input power is available, integrate successive watt readings using their mean multiplied by elapsed seconds divided by 3,600,000. Label the result estimated. Start with a configurable 60-second interval.
3. If the device reports only DC output, label that quantity separately. It excludes PSU losses. Rated PSU capacity is never a consumption reading.

Never add a chassis total to its individual PSU readings. A metered PDU can provide a comparison when every feed is mapped to the correct node. Facility cooling, UPS losses, fixed fees and demand charges require separate inputs.

## Time and quality

- Store measurement times in UTC. Split reports by local day and billing cycle using the location timezone.
- Flag gaps longer than three expected sampling intervals. Do not fill missing power samples with zero or carry the last wattage indefinitely.
- A continuous cumulative counter can recover a missing interval total. If the gap crosses a tariff or day boundary, show uncertainty in the allocation.
- Report coverage, source, last successful reading and measured versus estimated energy. Suppress projections when coverage is insufficient.
- Keep raw readings for a proposed 30 days and hourly and daily aggregates for a proposed 24 months. Confirm retention after sizing the pilot.

## Pricing

Keep a dated history of currency, price per kWh, VAT percentage, tax-inclusive flag, timezone and billing day. A node override takes precedence over its location rate. A missing tariff yields an unpriced consumption record. Avoid combining currencies into a single amount.

Apply the effective rate to each interval. Sum unrounded values before rounding currency totals. Show net cost, VAT and gross cost separately. Editing a future tariff must preserve historical reports.

### Example for one node

Assume a constant 350 W AC input, 9.90 TRY/kWh excluding VAT and an illustrative 20% VAT rate.

| Period | Energy | Net TRY | VAT TRY | Gross TRY |
| --- | ---: | ---: | ---: | ---: |
| 24 hours | 8.40 kWh | 83.16 | 16.63 | 99.79 |
| 30 days | 252.00 kWh | 2,494.80 | 498.96 | 2,993.76 |

The tariff and tax rate are operator inputs. The report estimates the energy component of the bill. Keep any future per-VM cost allocation explicitly labeled as an estimate.
