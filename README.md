Génération de numéros d'inventaire

Cette extension vous permet de générer automatiquement un numéro d'inventaire. La configuration donne la possibilité de définir :

* Les types qui nécessitent cette automatisation
* Les modèles de numéros à générer
* Si les compteurs sont globaux ou spécifiques pour chaque type

Inventory numbers generation

This plugin enables inventory numbers automatic generation. The configuration allows you to define :

* The types for which automatic generation is enabled
* Inventory number templates
* If counters are globals or type specific

TS24 custom behavior
====================

* Non-empty inventory numbers are checked for duplicates across managed asset
  types before an item is added or updated. The current item is excluded when
  validating an edit. Empty strings and NULL values are allowed.
* Duplicate comparison follows the database column collation. On the TS24
  database (utf8mb4_unicode_ci), comparisons are case-insensitive.
* Generate and Regenerate allocate a fresh number even when the existing
  inventory number is NULL, empty, or already populated.
* CCDC (PluginGenericobjectCcdcbanghe) uses independent counters by category:
  BAN_, GHE_, TU_, DIEN_, and CCDC_. The full generated value is still checked
  against all managed asset types before it is accepted.
* The duplicate check is a pre-write validation. It intentionally does not
  serialize concurrent edits or add database-level unique constraints; any
  rare concurrent duplicate can be reviewed and corrected by an administrator.
* Data Injection uses the standard GLPI add/update methods for ordinary asset
  imports, so the same pre-item hooks validate imported inventory numbers.
