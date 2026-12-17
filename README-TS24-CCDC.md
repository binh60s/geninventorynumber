# CCDC category-specific inventory numbers (TS24)

This branch adds category-specific numbering for the GLPI Generic Objects type
`PluginGenericobjectCcdcbanghe` only. All other itemtypes keep the stock
GenInventoryNumber template and per-itemtype/global counter behavior.

## Category mapping

The Generic Objects category IDs are stable keys; category display names may
be renamed without changing the mapping.

| Category ID | Category | Prefix |
|---:|---|---|
| 1 | Bàn | `BAN_` |
| 2 | Ghế | `GHE_` |
| 3 | Tủ, kệ | `TU_` |
| 4 | Thiết bị điện, điện tử | `DIEN_` |
| 6 | CCDC khác | `CCDC_` |

Generated format is prefix plus a minimum three-digit sequence, e.g.
`BAN_010`, `GHE_009`, `TU_002`, `DIEN_001`, `CCDC_001`.
The sequence expands naturally beyond 999.

## Existing numbers and counters

On first use of a category, its counter is initialized from the largest
numeric suffix already present in `otherserial` for that category. Both
legacy values without an underscore (such as `BAN001`) and values with an
underscore are recognized. Existing `otherserial` values are not rewritten.
Thus the existing 9 Bàn, 8 Ghế, and 1 Tủ/kệ records continue at 010, 009,
and 002 respectively.

The counter table
`glpi_plugin_geninventorynumber_category_counters` is created lazily by the
plugin. Each counter is keyed by itemtype and category ID. Allocation uses an
atomic database increment, preventing duplicate numbers when two users
generate at the same time. A failed save may leave a harmless gap; numbers are
never reused.

## Behavior

- Generate only acts on records whose `otherserial` is blank.
- Regenerate intentionally overwrites `otherserial` for selected records.
- Existing GenInventoryNumber CREATE/UPDATE profile rights remain in force.
- Manual `otherserial` edits remain governed by GLPI item/profile/entity rights.
- Data Injection configuration and OCS mapping are not changed.
- No category exception list is used; an unmapped CCDC category fails number
  generation instead of silently receiving a wrong prefix.
- Other GLPI itemtypes are unaffected.

## Deployment

See [DEPLOYMENT-VI.md](DEPLOYMENT-VI.md) for the server update and rollback
commands. Deploy the two changed PHP files only after taking backups and
checking PHP syntax.
