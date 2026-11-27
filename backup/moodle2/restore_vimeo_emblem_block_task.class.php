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
 * Restore task for the Vimeo emblem block.
 *
 * @package   block_vimeo_emblem
 * @copyright 2026 Henrique
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Restores the block content file area with the block instance.
 */
class restore_vimeo_emblem_block_task extends restore_block_task {

    /**
     * No extra settings.
     */
    protected function define_my_settings() {
    }

    /**
     * No extra steps. Block config and files are handled by the core block step.
     * The badge id is remapped in after_restore(), once badges exist.
     */
    protected function define_my_steps() {
    }

    /**
     * Point the block at the restored badge, or clear the id when it cannot be mapped.
     *
     * Badges are restored after blocks, so this runs from the final restore task.
     */
    public function after_restore() {
        global $CFG, $DB;

        $blockid = $this->get_blockid();
        if (empty($blockid)) {
            return;
        }

        $instance = $DB->get_record('block_instances', ['id' => $blockid], 'id, configdata');
        if (!$instance || empty($instance->configdata)) {
            return;
        }

        $config = $this->decode_configdata($instance->configdata);
        $oldid = (int)($config->badgeid ?? 0);
        if ($oldid <= 0) {
            return;
        }

        $mapping = restore_dbops::get_backup_ids_record($this->get_restoreid(), 'badge', $oldid);
        if ($mapping && !empty($mapping->newitemid)) {
            $config->badgeid = (int)$mapping->newitemid;
        } else {
            require_once($CFG->libdir . '/badgeslib.php');
            $badge = $DB->get_record('badge', ['id' => $oldid], 'id, courseid, type');
            $courseid = (int)$this->get_courseid();
            $samecourse = $badge
                && (int)$badge->type === BADGE_TYPE_COURSE
                && (int)$badge->courseid === $courseid;
            if (!$samecourse) {
                $config->badgeid = 0;
            }
        }

        if ((int)$config->badgeid === $oldid) {
            return;
        }

        $DB->set_field(
            'block_instances',
            'configdata',
            base64_encode(serialize($config)),
            ['id' => $blockid]
        );
    }

    /**
     * File areas owned by the block.
     *
     * @return string[] File area names.
     */
    public function get_fileareas() {
        return ['content'];
    }

    /**
     * Config fields that contain links or pluginfile placeholders.
     *
     * @return string[] Config attribute names.
     */
    public function get_configdata_encoded_attributes() {
        return ['text'];
    }

    /**
     * No extra decode contents. The core block restore already processes config text.
     *
     * @return array Decode contents.
     */
    public static function define_decode_contents() {
        return [];
    }

    /**
     * No custom decode rules.
     *
     * @return array Decode rules.
     */
    public static function define_decode_rules() {
        return [];
    }
}
