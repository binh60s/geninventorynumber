<?php

/**
 * -------------------------------------------------------------------------
 * GenInventoryNumber plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GenInventoryNumber.
 *
 * GenInventoryNumber is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * GenInventoryNumber is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with GenInventoryNumber. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2008-2022 by GenInventoryNumber plugin team.
 * @license   GPLv3 https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://github.com/pluginsGLPI/geninventorynumber
 * -------------------------------------------------------------------------
 */

use Glpi\Toolbox\Sanitizer;

class PluginGeninventorynumberGeneration
{
    /**
     * Flag that indicates whether serial update is allowed.
     * Flag is set to true during massive plugin_geninventorynumber_generate/plugin_geninventorynumber_overwrite
     * massive actions process, as this is the only place that should be used to update serial numbers when plugin is active.
     * @var boolean
     */
    private static $serial_update_allowed = false;

    /**
     * CCDC (Generic Objects) uses an independent counter for each category.
     * The category IDs are the stable keys; display names can be renamed freely.
     */
    private static function isCcdcItem(CommonDBTM $item)
    {
        return get_class($item) === 'PluginGenericobjectCcdcbanghe';
    }

    private static function getCcdcCategoryMap()
    {
        return [
            1 => 'BAN_',
            2 => 'GHE_',
            3 => 'TU_',
            4 => 'DIEN_',
            6 => 'CCDC_',
        ];
    }

    private static function getInventoryTables()
    {
        return [
            'glpi_appliances', 'glpi_cables', 'glpi_certificates',
            'glpi_computers', 'glpi_consumableitems', 'glpi_enclosures',
            'glpi_monitors', 'glpi_networkequipments', 'glpi_passivedcequipments',
            'glpi_pdus', 'glpi_peripherals', 'glpi_phones', 'glpi_printers',
            'glpi_racks', 'glpi_softwarelicenses', 'glpi_unmanageds',
            'glpi_plugin_genericobject_ccdcbanghes',
            'glpi_plugin_genericobject_tscdvohinhs',
        ];
    }

    private static function isDuplicateInventoryNumber(CommonDBTM $item, $number, $exclude_current = true)
    {
        global $DB;
        if ($number === null || $number === '') {
            return false;
        }
        $current_table = $item->getTable();
        $current_id = (int) $item->getID();
        if ($current_id <= 0 && isset($item->input['id'])) {
            $current_id = (int) $item->input['id'];
        }
        foreach (self::getInventoryTables() as $table) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            $iterator = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => $table,
                'WHERE'  => ['otherserial' => $number],
            ]);
            foreach ($iterator as $row) {
                if ($exclude_current && $table === $current_table && $current_id > 0 && (int) $row['id'] === $current_id) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    private static function getUniqueInventoryNumber($config, CommonDBTM $item)
    {
        for ($attempt = 0; $attempt < 10000; $attempt++) {
            $number = self::autoName($config, $item);
            if ($number === false) {
                return false;
            }
            if (!self::isDuplicateInventoryNumber($item, $number, false)) {
                return $number;
            }
            if (!self::isCcdcItem($item)) {
                if ($config['use_index']) {
                    PluginGeninventorynumberConfig::updateIndex();
                } else {
                    PluginGeninventorynumberConfigField::updateIndex(get_class($item));
                }
            }
        }
        return false;
    }

    /**
     * Allocate the next number atomically for a CCDC category.
     * Existing values with or without the underscore are considered when
     * initializing a category counter (e.g. BAN001 -> next BAN_010).
     */
    private static function getNextCcdcNumber(CommonDBTM $item)
    {
        global $DB;

        $category_field = 'plugin_genericobject_ccdcbanghecategories_id';
        $category_id = 0;
        if (isset($item->input[$category_field])) {
            $category_id = (int) $item->input[$category_field];
        } elseif (isset($item->fields[$category_field])) {
            $category_id = (int) $item->fields[$category_field];
        }

        $category_map = self::getCcdcCategoryMap();
        if (!isset($category_map[$category_id])) {
            return false;
        }

        $default_prefix = $category_map[$category_id];
        $table = 'glpi_plugin_geninventorynumber_category_counters';

        if (!$DB->tableExists($table)) {
            $charset = DBConnection::getDefaultCharset();
            $collation = DBConnection::getDefaultCollation();
            $sql = "CREATE TABLE IF NOT EXISTS `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(255) NOT NULL,
                `category_id` int unsigned NOT NULL,
                `prefix` varchar(100) NOT NULL DEFAULT '',
                `last_number` bigint unsigned NOT NULL DEFAULT 0,
                `date_mod` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_itemtype_category` (`itemtype`, `category_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation;";
            $DB->doQueryOrDie($sql, 'Unable to create CCDC category counter table');
        } elseif (!$DB->fieldExists($table, 'prefix')) {
            $DB->doQueryOrDie("ALTER TABLE `$table` ADD COLUMN `prefix` varchar(100) NOT NULL DEFAULT '' AFTER `category_id`", 'Unable to add CCDC category prefix');
        }

        $itemtype = $DB->escape(get_class($item));
        $existing_counter = $DB->request([
            'SELECT' => ['id', 'prefix'],
            'FROM'   => $table,
            'WHERE'  => [
                'itemtype'   => get_class($item),
                'category_id' => $category_id,
            ],
        ]);

        if (!$existing_counter || !$existing_counter->count()) {
            // Seed the first counter from existing inventory numbers.
            $last_number = 0;
            $iterator = $DB->request([
                'SELECT' => ['otherserial'],
                'FROM'   => 'glpi_plugin_genericobject_ccdcbanghes',
                'WHERE'  => [$category_field => $category_id],
            ]);
            $base_prefix = preg_quote(rtrim($default_prefix, '_'), '/');
            foreach ($iterator as $row) {
                if (preg_match('/^' . $base_prefix . '_?(\\d+)$/', (string) $row['otherserial'], $matches)) {
                    $last_number = max($last_number, (int) $matches[1]);
                }
            }

            $DB->insert($table, [
                'itemtype' => get_class($item),
                'category_id' => $category_id,
                'prefix' => $default_prefix,
                'last_number' => $last_number,
            ]);
            $prefix = $default_prefix;
        } else {
            $counter = $existing_counter->current();
            $prefix = $counter['prefix'] !== '' ? $counter['prefix'] : $default_prefix;
            if ($counter['prefix'] === '') {
                $DB->update($table, ['prefix' => $prefix], [
                    'itemtype' => get_class($item),
                    'category_id' => $category_id,
                ]);
            }
        }
        for ($attempt = 0; $attempt < 10000; $attempt++) {
            $DB->doQueryOrDie(
                "UPDATE `$table`
                 SET `last_number` = LAST_INSERT_ID(`last_number` + 1)
                 WHERE `itemtype` = '$itemtype' AND `category_id` = $category_id",
                'Unable to allocate the next CCDC category number'
            );
            $result = $DB->request('SELECT LAST_INSERT_ID() AS next_number');
            if (!$result || !$result->count()) {
                return false;
            }
            $next_number = (int) $result->current()['next_number'];
            $candidate = $prefix . Toolbox::str_pad($next_number, 3, '0', STR_PAD_LEFT);
            if (!self::isDuplicateInventoryNumber($item, $candidate, false)) {
                return $candidate;
            }
        }
        return false;
    }

    public static function autoName($config, CommonDBTM $item)
    {
        if (self::isCcdcItem($item)) {
            return self::getNextCcdcNumber($item);
        }

        $template = Sanitizer::unsanitize($config['template']);

        $pattern = '/'
          . '^(?<prefix>.*)'    // capture every char located before the "autonum" part
          . '<'                 // "<" char that indicates beginning of the "autonum" part
          . '(?<autonum>'
          . '.*?'               // capture chars located before the # mask part (lazy ? quantifier prevent inclusion of < in "autonum" part)
          . '#{1,10}'           // # mask part
          . '.*?'               // capture chars located after the # mask part (lazy ? quantifier prevent inclusion of > in "autonum" part)
          . ')'
          . '>'                 // ">" char that indicates ending the "autonum" part
          . '(?<suffix>.*)$'    // capture every char located after the "autonum" part
          . '/';
        $matches = [];
        if (preg_match($pattern, $template, $matches) !== 1) {
            return $config['template']; // Return verbatim value
        }

        $prefix  = $matches['prefix'];
        $autonum = $matches['autonum'];
        $suffix  = $matches['suffix'];

        // Find # mask length.
        // autonum par may contains # at multiple places, for instance <#\Y-\m-\d_######>, so we try to find
        // the longer "#" suite.
        $mask = null;
        for ($i = 10; $i > 0; $i--) {
            $mask = str_repeat('#', $i);
            if (strpos($autonum, str_repeat('#', $i)) !== false) {
                break;
            }
        }

        $numero = $config['use_index']
         ? PluginGeninventorynumberConfig::getNextIndex()
         : PluginGeninventorynumberConfigField::getNextIndex($config['itemtype']);

        $autonum = str_replace(
            [
                $mask,
                '\\y',
                '\\Y',
                '\\m',
                '\\d',
                '\\s',
                '\\n',
                '\\g',
            ],
            [
                Toolbox::str_pad($numero, strlen($mask), '0', STR_PAD_LEFT),
                date('y'),
                date('Y'),
                date('m'),
                date('d'),
                $item->input['serial'] ?? $item->fields['serial'] ?? '',
                $item->input['name']   ?? $item->fields['name'] ?? '',
                '',
            ],
            $autonum,
        );

        $result = $prefix . $autonum . $suffix;

        return Sanitizer::sanitize($result);
    }

    /**
     * @override CommonDBTM::preItemAdd
     */
    public static function preItemAdd(CommonDBTM $item)
    {
        $config = PluginGeninventorynumberConfigField::getConfigFieldByItemType(get_class($item));

        // For CCDC imports, generate only when otherserial is empty.
        // Preserve any inventory number explicitly supplied by Data Injection.
        $should_generate_number = !self::isCcdcItem($item)
            || (
                is_array($item->input)
                && (
                    !array_key_exists('otherserial', $item->input)
                    || $item->input['otherserial'] === null
                    || $item->input['otherserial'] === ''
                    || $item->input['otherserial'] === 'NULL'
                )
            );

        if (in_array(get_class($item), PluginGeninventorynumberConfigField::getEnabledItemTypes())) {
            if (
                $should_generate_number
                && PluginGeninventorynumberConfig::isGenerationActive()
                && PluginGeninventorynumberConfigField::isActiveForItemType(get_class($item))
            ) {
                $generated_number = self::getUniqueInventoryNumber($config, $item);
                if ($generated_number === false) {
                    $item->input = false;
                    if (!isCommandLine()) {
                        Session::addMessageAfterRedirect(
                            __('Unable to generate an unused inventory number. Check the CCDC category mapping and existing numbers.', 'geninventorynumber'),
                            true,
                            ERROR
                        );
                    }
                    return;
                }
                $item->input['otherserial'] = $generated_number;
                if (!isCommandLine()) {
                    Session::addMessageAfterRedirect(sprintf(__('An inventory number have been generated (%1$s)', 'geninventorynumber'), $item->input['otherserial']), true);
                }

                if (!self::isCcdcItem($item)) {
                    if ($config['use_index']) {
                        PluginGeninventorynumberConfig::updateIndex();
                    } else {
                        PluginGeninventorynumberConfigField::updateIndex(get_class($item));
                    }
                }
            }
        }

        if (
            is_array($item->input)
            && array_key_exists('otherserial', $item->input)
            && self::isDuplicateInventoryNumber($item, $item->input['otherserial'])
        ) {
            $item->input = false;
            if (!isCommandLine()) {
                Session::addMessageAfterRedirect(
                    __('This inventory number is already assigned to another asset.', 'geninventorynumber'),
                    true,
                    ERROR
                );
            }
        }
    }

    /**
     * @override CommonDBTM::preItemUpdate
     */
    public static function preItemUpdate(CommonDBTM $item)
    {
        if (
            is_array($item->input)
            && array_key_exists('otherserial', $item->input)
            && self::isDuplicateInventoryNumber($item, $item->input['otherserial'])
        ) {
            $item->input = false;
            if (!isCommandLine()) {
                Session::addMessageAfterRedirect(
                    __('This inventory number is already assigned to another asset.', 'geninventorynumber'),
                    true,
                    ERROR
                );
            }
        }
    }

    /**
     * @since version 0.85
     *
     * @see CommonDBTM::showMassiveActionsSubForm()
    **/
    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        /** @var array $GENINVENTORYNUMBER_TYPES */
        global $GENINVENTORYNUMBER_TYPES;

        // KK TODO: check if MassiveAction itemtypes are concerned
        //if (in_array ($options['itemtype'], $GENINVENTORYNUMBER_TYPES)) {
        switch ($ma->getAction()) {
            case 'plugin_geninventorynumber_generate':
            case 'plugin_geninventorynumber_overwrite':
                echo '&nbsp;<input type="submit" name="massiveaction" class="submit" value="' .
                 _sx('button', 'Add') . '" >';
                break;
            default:
                break;
        }

        return true;
    }

    /**
     * Generate numbers from a massive update
     *
     * @since 9.1+1.0
     *
     * @param CommonDBTM $item Existing item to update
     */
    public static function doMassiveUpdate(CommonDBTM $item)
    {
        if (!in_array(get_class($item), PluginGeninventorynumberConfigField::getEnabledItemTypes())) {
            return false;
        }

        $config = PluginGeninventorynumberConfigField::getConfigFieldByItemType(get_class($item));

        $tmp    = clone $item;
        $values = ['id' => $item->getID()];

        if (
            PluginGeninventorynumberConfig::isGenerationActive()
            && PluginGeninventorynumberConfigField::isActiveForItemType(get_class($item))
        ) {
            $generated_number = self::getUniqueInventoryNumber($config, $item);
            if ($generated_number === false) {
                return false;
            }
            $values['otherserial']   = $generated_number;
            $values['massiveaction'] = true;

            self::$serial_update_allowed = true;
            $success                     = $tmp->update($values);
            self::$serial_update_allowed = false;

            if (!$success) {
                return false;
            }
            if (!self::isCcdcItem($item)) {
                if ($config['use_index']) {
                    PluginGeninventorynumberConfig::updateIndex();
                } else {
                    PluginGeninventorynumberConfigField::updateIndex(get_class($item));
                }
            }

            return true;
        } else {
            $values['otherserial'] = '';

            return $tmp->update($values);
        }
    }

    /**
     * @since version 0.85
     *
     * @see CommonDBTM::processMassiveActionsForOneItemtype()
    **/
    public static function processMassiveActionsForOneItemtype(
        MassiveAction $ma,
        CommonDBTM $item,
        array $ids
    ) {
        switch ($ma->getAction()) {
            case 'plugin_geninventorynumber_generate':
            case 'plugin_geninventorynumber_overwrite':
                //KK Not sure we could have multiple itemtimes
                foreach ($ma->getItems() as $itemtype => $ids) {
                    foreach ($ids as $id) {
                        $item = new $itemtype();

                        if (!$item->getFromDB($id)) {
                            $ma->itemDone($itemtype, $id, MassiveAction::ACTION_KO);
                            continue;
                        }

                        if ($ma->getAction() == 'plugin_geninventorynumber_generate') {
                            // Generate a fresh inventory number for every selected item,
                            // replacing any existing value (NULL, empty, or populated).
                            if (!Session::haveRight('plugin_geninventorynumber', CREATE)) {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_NORIGHT);
                            } elseif (self::doMassiveUpdate($item)) {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_OK);
                            } else {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_KO);
                            }
                        }

                        //Or is overwrite action is selected
                        if (($ma->getAction() == 'plugin_geninventorynumber_overwrite')) {
                            if (!Session::haveRight('plugin_geninventorynumber', UPDATE)) {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_NORIGHT);
                            } elseif (self::doMassiveUpdate($item)) {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_OK);
                            } else {
                                $ma->itemDone($itemtype, $id, MassiveAction::ACTION_KO);
                            }
                        }
                    }
                }
                break;

            default:
                break;
        }
    }
}
