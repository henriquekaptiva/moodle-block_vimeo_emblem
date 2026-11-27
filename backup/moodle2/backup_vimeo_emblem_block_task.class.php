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
 * Backup task for the Vimeo emblem block.
 *
 * @package   block_vimeo_emblem
 * @copyright 2026 Henrique
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Includes the block content file area in a course backup.
 */
class backup_vimeo_emblem_block_task extends backup_block_task {

    /**
     * No extra settings.
     */
    protected function define_my_settings() {
    }

    /**
     * No extra steps. Block config and files are handled by the core block step.
     */
    protected function define_my_steps() {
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
     * Encode links in arbitrary content.
     *
     * @param string $content Content that may contain links.
     * @return string Encoded content.
     */
    public static function encode_content_links($content) {
        return $content;
    }
}
