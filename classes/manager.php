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
 * Progress tracking and badge issuance for the Vimeo emblem block.
 *
 * @package   block_vimeo_emblem
 * @copyright 2026 Henrique
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_vimeo_emblem;

defined('MOODLE_INTERNAL') || die();

/**
 * Stores unique watched seconds and issues the configured course badge.
 */
class manager {

    /** Maximum video duration accepted, in seconds (12 hours). */
    const MAX_DURATION = 43200;

    /** Maximum newly watched seconds stored from one request. */
    const MAX_NEW_SECONDS = 15;

    /**
     * Merge newly watched seconds, persist progress, and issue the badge when due.
     *
     * The video id must be the one embedded in the block. Duration comes from the
     * block settings or from one Vimeo response, never from the browser.
     *
     * @param int $instanceid Block instance id.
     * @param int $userid User id.
     * @param string $videoid Vimeo video id.
     * @param int[] $seconds Newly watched whole seconds.
     * @return array{percent: float, completed: bool, badgeissued: bool, accepted: int[]} Progress result.
     */
    public static function save_progress(int $instanceid, int $userid, string $videoid, array $seconds): array {
        global $CFG, $DB;

        $instance = $DB->get_record('block_instances', [
            'id' => $instanceid,
            'blockname' => 'vimeo_emblem',
        ], '*', MUST_EXIST);

        $config = self::load_config($instance);
        $configuredid = self::configured_video_id($config);
        if ($configuredid === '' || $videoid !== $configuredid) {
            throw new \invalid_parameter_exception('videoid');
        }

        $threshold = self::normalise_threshold($config->threshold ?? 95);
        $now = time();

        $record = $DB->get_record('block_vimeo_emblem', [
            'instanceid' => $instanceid,
            'userid' => $userid,
            'videoid' => $videoid,
        ]);

        $duration = self::resolve_duration($config, $record ?: null, $videoid, $now);
        $limit = $duration > 0 ? $duration : (float)self::MAX_DURATION;
        $clean = self::sanitise_seconds($seconds, $limit);

        $watched = [];
        if ($record && !empty($record->watched)) {
            $decoded = json_decode($record->watched, true);
            if (is_array($decoded)) {
                $watched = array_map('intval', $decoded);
            }
        }

        $known = [];
        foreach ($watched as $second) {
            $known[(int)$second] = true;
        }
        $fresh = self::limit_new_seconds($clean, $watched, $record ?: null, $now);
        $freshmap = [];
        foreach ($fresh as $second) {
            $freshmap[(int)$second] = true;
        }

        $watched = array_values(array_unique(array_merge($watched, $fresh)));
        sort($watched, SORT_NUMERIC);
        if ($duration > 0) {
            $maxsecond = (int)ceil($duration);
            $inrange = [];
            foreach ($watched as $second) {
                $second = (int)$second;
                if ($second >= 0 && $second <= $maxsecond) {
                    $inrange[$second] = $second;
                }
            }
            $watched = array_values($inrange);
        }

        if ($duration > 0) {
            $possible = max(1, (int)round($duration));
            $percent = min(100, round((count($watched) / $possible) * 100, 2));
            $completed = $percent >= $threshold ? 1 : 0;
            // One request cannot create the row and issue the badge. Later requests
            // still have to cover the stored seconds in real time.
            $started = $record ? (int)$record->timecreated : $now;
            if (!$record || ($now - $started) + 2 < count($watched)) {
                $completed = 0;
            }
        } else {
            $percent = 0;
            $completed = 0;
        }

        $cleanmap = [];
        foreach ($clean as $second) {
            $cleanmap[(int)$second] = true;
        }
        $accepted = [];
        foreach ($seconds as $second) {
            $second = (int)$second;
            if (!isset($cleanmap[$second]) || isset($known[$second]) || isset($freshmap[$second])) {
                $accepted[$second] = $second;
            }
        }
        $accepted = array_values($accepted);

        $data = (object) [
            'instanceid' => $instanceid,
            'userid' => $userid,
            'videoid' => $videoid,
            'watched' => json_encode($watched),
            'duration' => $duration,
            'percent' => $percent,
            'completed' => $completed,
            'badgeissued' => $record ? (int)$record->badgeissued : 0,
            'timemodified' => $now,
        ];

        if ($record) {
            $data->id = $record->id;
            $DB->update_record('block_vimeo_emblem', $data);
        } else {
            $data->timecreated = $now;
            $data->id = $DB->insert_record('block_vimeo_emblem', $data);
        }

        $badgeissued = !empty($data->badgeissued);
        if ($completed && !$badgeissued && !empty($config->badgeid)) {
            require_once($CFG->libdir . '/badgeslib.php');
            $badgeissued = self::issue_badge((int)$config->badgeid, $userid, $instance);
            if ($badgeissued) {
                $DB->set_field('block_vimeo_emblem', 'badgeissued', 1, ['id' => $data->id]);
            }
        }

        return [
            'percent' => (float)$percent,
            'completed' => (bool)$completed,
            'badgeissued' => (bool)$badgeissued,
            'accepted' => $accepted,
        ];
    }

    /**
     * Issue a course (or site) badge to the user when it is active and not yet awarded.
     *
     * @param int $badgeid Badge id.
     * @param int $userid User id.
     * @param \stdClass $instance Block instance record.
     * @return bool True when the badge is issued or was already issued.
     */
    public static function issue_badge(int $badgeid, int $userid, \stdClass $instance): bool {
        global $CFG;

        require_once($CFG->libdir . '/badgeslib.php');

        try {
            if (class_exists('\core_badges\badge')) {
                $badge = new \core_badges\badge($badgeid);
            } else {
                $badge = new \badge($badgeid);
            }
        } catch (\Throwable $e) {
            debugging('block_vimeo_emblem: badge not found: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }

        if (!$badge->is_active()) {
            return false;
        }

        $coursecontext = \context_block::instance($instance->id)->get_course_context(false);
        if ((int)$badge->type === BADGE_TYPE_COURSE) {
            if (!$coursecontext || (int)$badge->courseid !== (int)$coursecontext->instanceid) {
                return false;
            }
        }

        if ($badge->is_issued($userid)) {
            return true;
        }

        try {
            $badge->issue($userid);
        } catch (\Throwable $e) {
            debugging('block_vimeo_emblem: could not issue badge: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }

        return $badge->is_issued($userid);
    }

    /**
     * Decode instance configdata.
     *
     * @param \stdClass $instance Block instance record.
     * @return \stdClass Instance configuration.
     */
    public static function load_config(\stdClass $instance): \stdClass {
        if (empty($instance->configdata)) {
            return new \stdClass();
        }
        $config = unserialize(base64_decode($instance->configdata), ['allowed_classes' => ['stdClass']]);
        return is_object($config) ? $config : new \stdClass();
    }

    /**
     * Keep threshold between 1 and 100.
     *
     * @param mixed $threshold Configured watch percentage.
     * @return float Threshold between 1 and 100.
     */
    public static function normalise_threshold($threshold): float {
        $threshold = (float)$threshold;
        if ($threshold <= 0) {
            return 95.0;
        }
        return min(100, $threshold);
    }

    /**
     * Video id embedded in the block text.
     *
     * @param \stdClass $config Block configuration.
     * @return string Numeric Vimeo id, or an empty string when the embed is missing.
     */
    public static function configured_video_id(\stdClass $config): string {
        $text = $config->text ?? '';
        if (!is_string($text) || $text === '') {
            return '';
        }
        if (preg_match('#vimeo\.com/video/(\d+)#', $text, $match)) {
            return $match[1];
        }
        return '';
    }

    /**
     * Keep only the new seconds that fit the time since the last save.
     *
     * @param int[] $seconds Sanitised second indexes from this request.
     * @param int[] $watched Seconds already stored.
     * @param \stdClass|null $record Existing progress row.
     * @param int $now Current timestamp.
     * @return int[] Seconds that may be stored now.
     */
    public static function limit_new_seconds(array $seconds, array $watched, ?\stdClass $record, int $now): array {
        $known = [];
        foreach ($watched as $second) {
            $known[(int)$second] = true;
        }
        $fresh = [];
        foreach ($seconds as $second) {
            $second = (int)$second;
            if (isset($known[$second]) || isset($fresh[$second])) {
                continue;
            }
            $fresh[$second] = $second;
        }

        if ($record) {
            $elapsed = max(0, $now - (int)$record->timemodified);
            $budget = $elapsed <= 0 ? 0 : (int)min(self::MAX_NEW_SECONDS, $elapsed + 1);
            $started = (int)$record->timecreated;
            if ($started <= 0) {
                $started = (int)$record->timemodified;
            }
            $room = max(0, ($now - $started) + 5 - count($known));
            $budget = (int)min($budget, $room);
        } else {
            $budget = 5;
        }

        $fresh = array_values($fresh);
        if (count($fresh) <= $budget) {
            return $fresh;
        }
        return array_slice($fresh, 0, $budget);
    }

    /**
     * Duration used to score watch progress.
     *
     * Teacher configuration wins. Otherwise the value already stored for this
     * user is reused. The first time, the site asks Vimeo and ignores the browser.
     *
     * @param \stdClass $config Block configuration.
     * @param \stdClass|null $record Existing progress row.
     * @param string $videoid Vimeo video id.
     * @param int $now Current timestamp.
     * @return float Duration in seconds, or 0 when it is not known yet.
     */
    private static function resolve_duration(\stdClass $config, ?\stdClass $record, string $videoid, int $now): float {
        $configured = (int)($config->duration ?? 0);
        if ($configured > 0) {
            return (float)min(self::MAX_DURATION, $configured);
        }
        if ($record && (float)$record->duration > 0) {
            return (float)min(self::MAX_DURATION, (float)$record->duration);
        }
        if ($record && ($now - (int)$record->timemodified) < 60) {
            return 0.0;
        }
        $html = is_string($config->text ?? null) ? $config->text : '';
        return self::fetch_oembed_duration($videoid, $html);
    }

    /**
     * Ask Vimeo for the public duration of one video.
     *
     * @param string $videoid Numeric Vimeo video id.
     * @param string $html Block HTML, used only to find an unlisted hash.
     * @return float Duration in seconds, or 0 when Vimeo does not return one.
     */
    private static function fetch_oembed_duration(string $videoid, string $html): float {
        if (!preg_match('/^\d{1,12}$/', $videoid)) {
            return 0.0;
        }

        $target = 'https://vimeo.com/' . $videoid;
        if (preg_match('/(?:\?|&|&amp;)h=([A-Za-z0-9]+)/', $html, $hash)) {
            $target .= '/' . $hash[1];
        }
        $url = 'https://vimeo.com/api/oembed.json?url=' . rawurlencode($target);

        try {
            $curl = new \curl();
            $curl->setopt([
                'CURLOPT_CONNECTTIMEOUT' => 3,
                'CURLOPT_TIMEOUT' => 5,
            ]);
            $response = $curl->get($url);
        } catch (\Throwable $e) {
            return 0.0;
        }

        if (!is_string($response) || $response === '' || $curl->get_errno()) {
            return 0.0;
        }
        $info = $curl->get_info();
        if (!is_array($info) || (int)($info['http_code'] ?? 0) !== 200) {
            return 0.0;
        }
        $data = json_decode($response);
        if (!is_object($data) || empty($data->duration)) {
            return 0.0;
        }
        $duration = (float)$data->duration;
        if ($duration < 1 || $duration > self::MAX_DURATION) {
            return 0.0;
        }
        return $duration;
    }

    /**
     * Keep only valid unique second indexes.
     *
     * @param array $seconds Reported second indexes.
     * @param float $duration Video duration in seconds.
     * @return int[] Valid unique second indexes.
     */
    public static function sanitise_seconds(array $seconds, float $duration): array {
        $max = (int)ceil(max(0, min(self::MAX_DURATION, $duration)));
        $clean = [];
        foreach ($seconds as $second) {
            $second = (int)$second;
            if ($second < 0 || $second > $max) {
                continue;
            }
            $clean[$second] = $second;
        }
        return array_values($clean);
    }
}
