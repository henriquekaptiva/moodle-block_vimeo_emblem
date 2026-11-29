<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Upgrade steps for the Vimeo emblem block.
 *
 * @package   block_vimeo_emblem
 * @copyright 2026 Henrique
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion Previously installed version.
 * @return bool True on success.
 */
function xmldb_block_vimeo_emblem_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026112700) {
        $table = new xmldb_table('block_vimeo_emblem');
        $field = new xmldb_field('videoid', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, '0', 'userid');
        $index = new xmldb_index('instance_user_video', XMLDB_INDEX_UNIQUE, ['instanceid', 'userid', 'videoid']);

        if ($dbman->table_exists($table) && $dbman->field_exists($table, $field)) {
            // videoid is part of the unique index. Moodle refuses to change the
            // column until that index is removed, and then the index is restored.
            if ($dbman->index_exists($table, $index)) {
                $dbman->drop_index($table, $index);
            }
            $dbman->change_field_default($table, $field);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        // Duration used to be whatever the browser sent. Clear it so the next
        // save records the teacher value or the duration returned by Vimeo.
        $DB->execute("UPDATE {block_vimeo_emblem} SET duration = 0");

        upgrade_plugin_savepoint(true, 2026112700, 'block', 'vimeo_emblem');
    }

    return true;
}
