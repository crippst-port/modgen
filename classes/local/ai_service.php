<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * AI service wrapper for the Module Generator plugin.
 *
 * @package     aiplacement_modgen
 * @copyright   2025 Tom Cripps <tom.cripps@port.ac.uk>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace aiplacement_modgen\local;

/**
 * Wraps the core AI subsystem to generate and validate module structures.
 */
class ai_service {
    /**
     * Validate module structure to catch malformed AI responses.
     *
     * Checks for common issues like empty or malformed theme/section structures.
     * Note: Double-encoded JSON is now handled in normalize_ai_response() which unwraps it automatically.
     *
     * @param array $data The decoded module data
     * @param string $structure Expected structure type ('theme' or 'weekly')
     * @return array ['valid' => bool, 'error' => string]
     */
    private static function validate_module_structure($data, $structure) {
        $structure = ($structure === 'theme') ? 'theme' : 'weekly';

        // Check if we have the expected top-level key.
        if ($structure === 'theme' && !isset($data['themes'])) {
            return ['valid' => false, 'error' => get_string('aivalidation_missingthemes', 'aiplacement_modgen')];
        }
        if ($structure === 'weekly' && !isset($data['sections'])) {
            return ['valid' => false, 'error' => get_string('aivalidation_missingsections', 'aiplacement_modgen')];
        }

        $items = $structure === 'theme' ? ($data['themes'] ?? []) : ($data['sections'] ?? []);

        // Check if array is empty.
        if (empty($items)) {
            return ['valid' => false, 'error' => get_string('aivalidation_noitems', 'aiplacement_modgen')];
        }

        // Check each theme/section for malformed structure.
        foreach ($items as $item) {
            if (!is_array($item)) {
                return ['valid' => false, 'error' => get_string('aivalidation_itemnotarray', 'aiplacement_modgen')];
            }

            // For theme structure, check weeks.
            if ($structure === 'theme') {
                if (!isset($item['weeks'])) {
                    return ['valid' => false, 'error' => get_string('aivalidation_missingweeks', 'aiplacement_modgen')];
                }
                if (!is_array($item['weeks'])) {
                    return ['valid' => false, 'error' => get_string('aivalidation_weeksnotarray', 'aiplacement_modgen')];
                }

                // Check each week.
                foreach ($item['weeks'] as $week) {
                    if (!is_array($week)) {
                        return ['valid' => false, 'error' => get_string('aivalidation_weeknotarray', 'aiplacement_modgen')];
                    }
                }
            }

            // Check if title exists and is not empty.
            if (!isset($item['title']) || trim($item['title']) === '') {
                return ['valid' => false, 'error' => get_string('aivalidation_missingtitle', 'aiplacement_modgen')];
            }
        }

        return ['valid' => true, 'error' => ''];
    }

    /**
     * Recursively normalise AI responses where some fields may be JSON encoded as strings.
     * This walks arrays/objects and attempts to json_decode string values that look like JSON.
     *
     * SPECIAL CASES:
     * 1. If the structure is wrapped in a single key (e.g. {module: {sections: [...]}}), it is unwrapped.
     * 2. Handles JSON strings with escaped newlines and quotes within field values.
     * 3. A structure stringified in a field is decoded in place; when that field is a theme or
     *    section summary, extract_misplaced_content_from_summaries() then lifts it out.
     *
     * @param mixed $value
     * @param bool $istoplevel Whether this is the top-level call (used for structure extraction)
     * @return mixed
     */
    private static function normalize_ai_response($value, $istoplevel = false) {
        // If it's an array, walk each element.
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalize_ai_response($v, false);
            }

            // Top-level extraction: check for wrapped structure pattern.
            if ($istoplevel && !empty($out)) {
                // Pattern 1: Single entry that contains the actual structure.
                if (count($out) === 1) {
                    foreach ($out as $item) {
                        // If we have a structure wrapped (e.g., {theme: {themes: [...]}}), unwrap it.
                        if (is_array($item) && (isset($item['themes']) || isset($item['sections']))) {
                            return $item;
                        }
                    }
                }
                // A structure stringified in the first item's summary has already been decoded by the walk
                // above; extract_misplaced_content_from_summaries() lifts it out.
            }

            return $out;
        }

        // If it's a string that looks like JSON, try to decode it.
        if (is_string($value)) {
            $trim = trim($value);
            if ($trim === '') {
                return $value;
            }

            // Fast check: starts with { or [ -> likely JSON.
            if (($trim[0] === '{') || ($trim[0] === '[')) {
                $decoded = json_decode($trim, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    // Recursively normalise decoded payload.
                    return self::normalize_ai_response($decoded, false);
                }

                // If direct decode failed, try unescaping first.
                $unescaped = self::unescape_json_string($trim);
                if ($unescaped !== $trim) {
                    $decoded = json_decode($unescaped, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        return self::normalize_ai_response($decoded, false);
                    }
                }
            }

            // Try unescaping common escapes (e.g. when AI returns a JSON string inside a JSON field).
            $unescaped = stripslashes($trim);
            if ($unescaped !== $trim) {
                if ((isset($unescaped[0]) && ($unescaped[0] === '{' || $unescaped[0] === '['))) {
                    $decoded = json_decode($unescaped, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        return self::normalize_ai_response($decoded, false);
                    }
                }
            }

            // As a last resort, take a module structure out of larger text. Only a structure: ordinary text
            // is full of brackets that are valid JSON on their own, such as a citation "[1]".
            if (preg_match('/(\{.*\}|\[.*\])/s', $trim, $m)) {
                $decoded = json_decode($m[1], true);
                if (is_array($decoded) && (isset($decoded['themes']) || isset($decoded['sections']))) {
                    return self::normalize_ai_response($decoded, false);
                }
            }

            // Nothing to decode.
            return $value;
        }

        // Scalars other than strings left unchanged.
        return $value;
    }

    /**
     * Extract full module structure that was misplaced in a summary field.
     *
     * If the AI put the entire themes/sections JSON in the summary of a single wrapper theme or section
     * instead of as the main list, use it as the content. Only a lone wrapper: when there are other
     * themes or sections, a structure in one summary (an example, say) must not replace them all.
     *
     * Summaries holding JSON have already been decoded by normalize_ai_response(), so only decoded
     * summaries are looked at.
     *
     * @param array $data The parsed response data
     * @return array The corrected data
     */
    private static function extract_misplaced_content_from_summaries($data) {
        if (!is_array($data)) {
            return $data;
        }

        $listkey = !empty($data['themes']) ? 'themes' : 'sections';
        if (empty($data[$listkey]) || !is_array($data[$listkey]) || count($data[$listkey]) !== 1) {
            return $data;
        }

        $wrapper = reset($data[$listkey]);
        $summary = is_array($wrapper) ? ($wrapper['summary'] ?? null) : null;
        if (!is_array($summary) || !(isset($summary['themes']) || isset($summary['sections']))) {
            return $data;
        }

        // Use the extracted content as the main data, preserving the template field.
        $summary['template'] = $data['template'] ?? get_string('aigeneratedvia', 'aiplacement_modgen');
        return $summary;
    }

    /**
     * Attempt to unescape common JSON escape sequences in string values.
     * Handles cases like literal \n, \t, \", \\ etc.
     *
     * @param string $str The string to unescape
     * @return string The unescaped string
     */
    private static function unescape_json_string($str) {
        // Handle common escape patterns that might be in the string
        // but not properly interpreted.
        $replacements = [
            '\\\\n' => "\n", // Literal \n -> newline.
            '\\\\t' => "\t", // Literal \t -> tab.
            '\\\\r' => "\r", // Literal \r -> carriage return.
            '\\\"' => '"', // Escaped quote -> quote.
            "\\\\" => "\\", // Escaped backslash -> backslash.
            '\\/' => '/', // Escaped forward slash -> slash.
        ];

        $result = $str;
        foreach ($replacements as $pattern => $replacement) {
            $result = str_replace($pattern, $replacement, $result);
        }

        // Also handle cases where we have double-escaped quotes or backslashes
        // e.g., \\\\" should become \".
        $result = str_replace('\\\\\\"', '\\"', $result);
        $result = str_replace('\\\\\\\\', '\\\\', $result);

        return $result;
    }

    /**
     * Recursively scan parsed JSON structure for stringified JSON in string fields.
     * If a string value looks like JSON, try to parse and decode it.
     * This handles cases where AI returns: {"themes": [{"summary": "{\"themes\": [...]}"}]}
     *
     * @param array $data The parsed JSON structure
     * @param int $depth Current recursion depth (to prevent infinite loops)
     * @return array The structure with deeply decoded JSON fields
     */
    private static function deep_unescape_stringified_json($data, $depth = 0) {
        // Prevent infinite recursion.
        if ($depth > 10) {
            return $data;
        }

        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as &$value) {
            if (is_string($value)) {
                // Check if string looks like it might be JSON.
                $trimmed = trim($value);
                if (
                    (strpos($trimmed, '{') === 0 && strrpos($trimmed, '}') === strlen($trimmed) - 1) ||
                    (strpos($trimmed, '[') === 0 && strrpos($trimmed, ']') === strlen($trimmed) - 1)
                ) {
                    // Try to decode as-is first.
                    $decoded = json_decode($trimmed, true);
                    if (is_array($decoded)) {
                        // Successfully decoded! Recursively process the decoded content.
                        $value = self::deep_unescape_stringified_json($decoded, $depth + 1);
                    } else {
                        // Try unescaping first, then decoding.
                        $unescaped = self::unescape_json_string($trimmed);
                        if ($unescaped !== $trimmed) {
                            $decoded = json_decode($unescaped, true);
                            if (is_array($decoded)) {
                                $value = self::deep_unescape_stringified_json($decoded, $depth + 1);
                            }
                        }
                    }
                }
            } else if (is_array($value)) {
                // Recursively process nested arrays.
                $value = self::deep_unescape_stringified_json($value, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * Convert a weekly structure (sections) into a themed structure (themes).
     *
     * Groups sections into themes by analyzing section titles for pedagogical coherence.
     * Creates wrapper themes and nests the sections as weeks within each theme.
     *
     * @param array $data The response data with 'sections' array
     * @return array The converted data with 'themes' array, or original if no sections found
     */
    private static function convert_sections_to_themes($data) {
        // If already has themes or no sections, return as-is.
        if (!isset($data['sections']) || !is_array($data['sections'])) {
            return $data;
        }

        $sections = $data['sections'];
        if (empty($sections)) {
            return $data;
        }

        // Group sections into themes based on pedagogical similarity
        // Strategy: Look for section titles that suggest thematic boundaries
        // Keywords that might start a new theme: "Module", "Unit", "Theme", "Section", "Part".
        $themes = [];

        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $title = $section['title'] ?? 'Untitled';

            // Check if this section should start a new theme
            // (titles containing "Theme", "Unit", "Module" suggest a new thematic grouping).
            $isthemestarter = preg_match('/^(theme|unit|module|part|section)\s+\d+|^(week|session)\s+\d+/i', $title);

            if (empty($themes) || $isthemestarter) {
                // Start a new theme.
                $themename = preg_match('/^(theme|unit|module)\s+(\d+)/i', $title, $m)
                    ? ucfirst($m[1]) . ' ' . $m[2]
                    : (preg_match('/^part\s+(\w+)/i', $title, $m2) ? 'Part: ' . $m2[1] : $title);

                $themes[] = [
                    'title' => $themename,
                    'summary' => $section['summary'] ?? '',
                    'weeks' => [],
                ];
            }
            $themeidx = count($themes) - 1;

            // The section becomes a week, keeping what the build reads from a week: its sessions
            // and learning design metadata.
            $week = [
                'title' => $title,
                'summary' => $section['summary'] ?? '',
            ];
            if (!empty($section['learningactivity_metadata']) && is_array($section['learningactivity_metadata'])) {
                $week['learningactivity_metadata'] = $section['learningactivity_metadata'];
            }

            if (!empty($section['sessions']) && is_array($section['sessions'])) {
                $week['sessions'] = $section['sessions'];
            } else {
                // No sessions of its own: an outline (lines as strings or {text: ...}) becomes the
                // session's description, which is the field the build reads.
                $outline = section_creation_service::outline_lines($section['outline'] ?? []);
                $activities = (isset($section['activities']) && is_array($section['activities'])) ? $section['activities'] : [];
                if ($outline || $activities) {
                    $week['sessions'] = [
                        'session' => [
                            'description' => implode("\n", $outline),
                            'activities' => $activities,
                        ],
                    ];
                }
            }

            $themes[$themeidx]['weeks'][] = $week;
        }

        // Return converted structure.
        $data['themes'] = $themes;
        unset($data['sections']);
        return $data;
    }

    /**
     * Generate formatted week dates based on course start date.
     * Each week is 7 days from the course start date.
     *
     * @param int $weeknumber The week number (1-based)
     * @param int $courseid Optional course ID to get start date from. Uses COURSE global if not provided.
     * @return string Formatted date range for the week (e.g., "Jan 6 - Jan 12, 2025")
     */
    private static function get_week_date_range($weeknumber, $courseid = null) {
        global $COURSE;

        // Get course object if courseid provided.
        if (!empty($courseid)) {
            $course = get_course($courseid);
        } else {
            $course = $COURSE;
        }

        // Get course start date.
        $startdate = !empty($course->startdate) ? $course->startdate : time();

        // Calculate week start date (Monday of week number)
        // Week 1 starts on the course start date.
        $weekstartdate = $startdate + (($weeknumber - 1) * 7 * 24 * 60 * 60);
        $weekenddate = $weekstartdate + (6 * 24 * 60 * 60); // 6 days later = Sunday

        // Format as "Jan 6 - 12", or "Jan 27 - Feb 2" for a week that runs into the next month.
        $startformatted = userdate($weekstartdate, '%b %d', 99999);
        $samemonth = userdate($weekstartdate, '%m', 99999, false) === userdate($weekenddate, '%m', 99999, false);
        $endformatted = userdate($weekenddate, $samemonth ? '%d' : '%b %d', 99999);

        return "{$startformatted} - {$endformatted}";
    }

    /**
     * Empty the summary of every theme in a generated structure.
     *
     * Themes are containers for weeks, so generated themes get no description. Doing it here, where
     * the AI output enters the plugin, lets the section builder keep any theme summary it is given,
     * such as a CSV description.
     *
     * @param array $data Decoded structure with a 'themes' list.
     * @return array The same structure with empty theme summaries.
     */
    public static function blank_theme_summaries(array $data): array {
        foreach ($data['themes'] ?? [] as $index => $theme) {
            if (is_array($theme)) {
                $data['themes'][$index]['summary'] = '';
            }
        }
        return $data;
    }

    /**
     * Count one AI request against the current user's hourly allowance.
     *
     * Uses a fixed window that starts at the first request (writing to the cache again does
     * not move it) and a lock around the read-modify-write so parallel requests cannot all
     * read the same count.
     *
     * @param int $limit Requests allowed per hour.
     * @return bool True if the request may proceed, false if the allowance is used up.
     */
    private static function consume_rate_limit(int $limit): bool {
        global $USER;

        $cache = \cache::make('aiplacement_modgen', 'ai_requests');
        $cachekey = 'user_' . $USER->id;

        $lock = \core\lock\lock_config::get_lock_factory('aiplacement_modgen_ratelimit')->get_lock($cachekey, 5);
        if (!$lock) {
            return false;
        }

        try {
            $window = $cache->get($cachekey);
            if (!is_array($window) || (time() - (int) $window['start']) >= HOURSECS) {
                $window = ['start' => time(), 'count' => 0];
            }
            if ($window['count'] >= $limit) {
                return false;
            }
            $window['count']++;
            $cache->set($cachekey, $window);
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The prompt sent to the AI: what to build, how much of it, the rules, the format, and a last check.
     *
     * One set of instructions with nothing in it contradicting anything else: mixed signals (a format
     * asking for one thing, a rule forbidding it) make a model follow neither reliably. The size is said
     * twice, once near the top and again at the very end, where it carries most weight.
     *
     * @param string $request What the user asked for, plus any CSV structure to keep
     * @param string $structure 'theme' or 'weekly'
     * @param requested_counts $counts How many weeks and themes were asked for
     * @param int|null $courseid Course, for the week dates
     * @return string
     */
    private static function build_prompt(string $request, string $structure, requested_counts $counts, $courseid): string {
        $guidance = get_config('aiplacement_modgen', 'baseprompt');
        if (empty($guidance)) {
            $guidance = "You are an expert Moodle learning content designer at a UK higher education institution " .
                "designing a Moodle module.";
        }
        $istheme = $structure === 'theme';

        $parts = [];
        $parts[] = trim($guidance) . "\n\n";
        $parts[] = "Your reply is read by a program, not a person: reply with ONE JSON object in the format under FORMAT, " .
            "and nothing else - no commentary, no markdown, no code fences. This applies even if you have been told " .
            "elsewhere to reply in plain text.\n\n";

        $parts[] = ($istheme ? "THEME GENERATION" : "WEEKLY GENERATION") . "\n";
        $parts[] = $istheme
            ? "Design a module made of themes. Each theme holds several teaching weeks; a theme is only a container.\n"
            : "Design a module made of sequential teaching weeks, one section per week.\n";
        $parts[] = "Every week has three sessions: \"presession\" (preparation before the live session), \"session\" " .
            "(the live session itself) and \"postsession\" (consolidation and reflection afterwards).\n";
        $parts[] = self::size_instruction($istheme, $counts) . "\n\n";

        $parts[] = "User request: " . trim($request) . "\n\n";

        $parts[] = self::rules($istheme, $courseid);

        $parts[] = "FORMAT\n";
        $parts[] = json_encode(self::format_example($istheme), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $parts[] = $istheme
            ? "(One theme and one week are shown; give every theme and every week in the same shape.)\n\n"
            : "(One week is shown; give every week in the same shape.)\n\n";

        $parts[] = "BEFORE YOU REPLY\n";
        $parts[] = self::size_check($istheme, $counts) . "\n";
        $parts[] = "- Reply with the JSON object only.\n";

        return implode('', $parts);
    }

    /**
     * The rules every theme, week and session follows.
     *
     * @param bool $istheme Themed module
     * @param int|null $courseid Course, for the week dates
     * @return string
     */
    private static function rules(bool $istheme, $courseid): string {
        $rules = [];
        $rules[] = "RULES\n";
        $rules[] = "- Use UK English spelling and conventions throughout (e.g. 'organise', 'colour', 'centre').\n";
        $rules[] = "- Titles are descriptive, never generic ('Data Analysis Fundamentals', not '" .
            ($istheme ? "Theme 1" : "Week 2") . "').\n";
        $rules[] = $istheme
            ? "- Each week title is its date range and its topic: 'Oct 18 - 24: Introduction to Cloud Computing'.\n"
            : "- Each section title is the week number, its date range and its topic: " .
                "'Week 1 (Oct 18 - 24): Introduction to Cloud Computing'.\n";
        if ($istheme) {
            $rules[] = "- Leave every theme's \"summary\" as an empty string \"\".\n";
        }
        $rules[] = "- Each week's \"summary\" is 2-3 plain sentences on what students will learn that week.\n";
        $rules[] = "- Each week's own learningactivity_metadata introduces the week: a welcoming name ('Welcome to this " .
            "week'), activityicon 'fa-graduation-cap' or similar, and instructions of 5-8 sentences giving context.\n";
        $rules[] = "- Each session has a \"description\" of 2-3 plain sentences, and learningactivity_metadata with a " .
            "descriptive name ('Pre-session Reading', 'Live Discussion') and instructions of 5-8 sentences.\n";
        $rules[] = "- activityicon is one of: '" . implode("', '", learningactivity_validator::get_valid_icons()) . "'.\n";
        $rules[] = "- learningmode is one of: 'Synchronous', 'Asynchronous', 'Not specified'.\n";
        $rules[] = "- learningtypes is a comma-separated list using only: Acquisition, Collaboration, Discussion, " .
            "Investigation, Practice, Production. 'Reflection' is not one: use Production or Practice.\n";
        $rules[] = "- duration is a number of minutes, written as a string of digits; groupactivity is true or false.\n";
        $rules[] = "- learningoutcomes_weekly is 2-3 learning outcomes separated by \\n.\n";
        $rules[] = "- Every value is plain text, or true/false: never JSON inside a string. Use only the keys shown " .
            "under FORMAT.\n";
        if (!empty($courseid)) {
            $rules[] = "- Include week dates in titles: \"" . self::get_week_date_range(1, $courseid) .
                "\" for the first week, not just \"Week 1\".\n";
        }
        $rules[] = "\n";
        return implode('', $rules);
    }

    /**
     * How big the module is, as an instruction.
     *
     * @param bool $istheme Themed module
     * @param requested_counts $counts What was asked for
     * @return string
     */
    private static function size_instruction(bool $istheme, requested_counts $counts): string {
        if (!$istheme) {
            if ($counts->weeks === null) {
                return "The request does not say how many weeks: choose a number that covers its content.";
            }
            return "The module has EXACTLY " . self::weeks($counts->weeks) . ": the \"sections\" array holds exactly " .
                "{$counts->weeks} " . ($counts->weeks === 1 ? "object" : "objects") . ", Week 1 to Week {$counts->weeks}. " .
                "Do not stop early, skip weeks or merge them.";
        }

        if ($counts->themes === null) {
            $text = "Generate 4-7 themes, as many as the content needs.";
        } else {
            $text = "Generate EXACTLY {$counts->themes} themes.";
        }
        if ($counts->weekspertheme !== null) {
            $text .= " Each theme holds EXACTLY " . self::weeks($counts->weekspertheme);
            $text .= $counts->themes !== null ? " (" . self::weeks($counts->weeks) . " in all)." : ".";
        } else if ($counts->weeks !== null) {
            $text .= " Share EXACTLY " . self::weeks($counts->weeks) . " in all between the themes.";
        }
        return $text . " Do not stop early, skip or merge themes or weeks.";
    }

    /**
     * "1 week" or "N weeks", for the prompt.
     *
     * @param int $count Weeks
     * @return string
     */
    private static function weeks(int $count): string {
        return $count === 1 ? '1 week' : "{$count} weeks";
    }

    /**
     * The size again, as a check to make before replying.
     *
     * @param bool $istheme Themed module
     * @param requested_counts $counts What was asked for
     * @return string
     */
    private static function size_check(bool $istheme, requested_counts $counts): string {
        if (!$istheme) {
            return $counts->weeks === null
                ? "- Every topic in the request has a week, and every week is complete."
                : "- Count the objects in \"sections\": there must be exactly {$counts->weeks}.";
        }
        $checks = [];
        if ($counts->themes !== null) {
            $checks[] = "- Count the objects in \"themes\": there must be exactly {$counts->themes}.";
        }
        if ($counts->weekspertheme !== null) {
            $checks[] = "- Count each theme's \"weeks\": every theme must have exactly {$counts->weekspertheme}.";
        } else if ($counts->weeks !== null) {
            $checks[] = "- Count all the weeks across the themes: there must be exactly {$counts->weeks}.";
        }
        return $checks
            ? implode("\n", $checks)
            : "- Every topic in the request is covered, and every theme and week is complete.";
    }

    /**
     * One complete example of the reply, the shape every theme and week must follow.
     *
     * @param bool $istheme Themed module
     * @return array
     */
    private static function format_example(bool $istheme): array {
        $session = fn(string $name, string $icon, string $duration, string $mode, string $types, string $outcomes) => [
            'description' => '2-3 sentences describing this session for students',
            'learningactivity_metadata' => [
                'name' => $name,
                'activityicon' => $icon,
                'instructions' => 'Detailed activity instructions (5-8 sentences)',
                'duration' => $duration,
                'learningmode' => $mode,
                'groupactivity' => false,
                'learningtypes' => $types,
                'learningoutcomes_weekly' => $outcomes,
            ],
        ];
        $week = [
            'title' => $istheme
                ? 'Oct 18 - 24: Introduction to Cloud Computing'
                : 'Week 1 (Oct 18 - 24): Introduction to Cloud Computing',
            'summary' => "2-3 sentences on the week's learning outcomes",
            'learningactivity_metadata' => [
                'name' => 'Welcome to this week',
                'activityicon' => 'fa-graduation-cap',
                'instructions' => 'Week introduction giving context and guidance (5-8 sentences)',
            ],
            'sessions' => [
                'presession' => $session(
                    'Pre-session Reading',
                    'fa-book-open',
                    '30',
                    'Asynchronous',
                    'Acquisition,Investigation',
                    "Identify key concepts\nAnalyse the reading\nSummarise the main ideas"
                ),
                'session' => $session(
                    'Live Discussion',
                    'fa-chalkboard-user',
                    '60',
                    'Synchronous',
                    'Discussion,Practice',
                    "Apply the concepts in discussion\nDemonstrate understanding"
                ),
                'postsession' => $session(
                    'Post-session Reflection',
                    'fa-pen-to-square',
                    '45',
                    'Asynchronous',
                    'Production,Practice',
                    "Reflect on the week's learning\nEvaluate your understanding"
                ),
            ],
        ];
        if (!$istheme) {
            return ['sections' => [$week]];
        }
        return ['themes' => [['title' => 'Cloud Foundations', 'summary' => '', 'weeks' => [$week]]]];
    }

    /**
     * The reply, with a 'count_warning' when it does not have the weeks or themes asked for.
     *
     * A short reply is still shown: the user can see what came back and decide to build it or generate
     * again, but must be told it is not what they asked for.
     *
     * @param array $structure Decoded, validated reply
     * @param string $structuretype 'theme' or 'weekly'
     * @param requested_counts $counts What was asked for
     * @return array
     */
    private static function with_count_warning(array $structure, string $structuretype, requested_counts $counts): array {
        $warning = $counts->shortfall($structure, $structuretype);
        if ($warning !== null) {
            $structure['count_warning'] = $warning;
        }
        return $structure;
    }

    /**
     * Generate module structure and content using AI.
     *
     * @param string $prompt User's input requirements
     * @param string $structure Module structure type (weekly/theme)
     * @param int $courseid Optional course ID for week date calculations
     * @param requested_counts|null $counts How many weeks and themes were asked for: read from $prompt when not given
     * @return array Module structure JSON, with 'count_warning' when the reply has a different number
     */
    public static function generate_module(
        $prompt,
        $structure = 'weekly',
        $courseid = null,
        ?requested_counts $counts = null
    ) {
        global $USER, $COURSE;

        // Honour the admin's AI configuration the way core's placements do: a provider must offer
        // generate_text, and the action must not be switched off for this placement. Checked before
        // the rate limit so a refused request does not use up the user's allowance.
        if (
            !\core_ai\manager::is_action_available(\core_ai\aiactions\generate_text::class)
            || !\core_ai\manager::is_action_enabled('aiplacement_modgen', \core_ai\aiactions\generate_text::class)
        ) {
            return [
                'activities' => [],
                'template' => get_string(
                    'aierror',
                    'aiplacement_modgen',
                    get_string('aierror_actionunavailable', 'aiplacement_modgen')
                ),
                'error' => true,
            ];
        }

        // SECURITY FIX: Check rate limit before making AI request.
        $ratelimit = get_config('aiplacement_modgen', 'ai_rate_limit');
        if ($ratelimit === false || $ratelimit === '') {
            $ratelimit = 10; // Default to 10 requests per hour.
        }
        $ratelimit = (int) $ratelimit;

        if ($ratelimit > 0 && !self::consume_rate_limit($ratelimit)) {
            return [
                'activities' => [],
                'template' => get_string('airatelimitexceeded', 'aiplacement_modgen'),
                'error' => true,
            ];
        }

        // Integrate with Moodle AI Subsystem Manager using generate_text action.
        try {
            if (!class_exists('\\core_ai\\manager') || !class_exists('\\core_ai\\aiactions\\generate_text')) {
                throw new \moodle_exception('aierror_nosubsystem', 'aiplacement_modgen');
            }

            $contextid = !empty($COURSE->id)
                ? \context_course::instance($COURSE->id)->id
                : \context_system::instance()->id;

            // Get the manager from the container (so tests can stand in for the provider) and ensure the
            // AI User Policy is accepted per subsystem design.
            $aimanager = \core\di::get(\core_ai\manager::class);
            if (!\core_ai\manager::get_user_policy_status($USER->id)) {
                return [
                    'activities' => [],
                    'template' => get_string('aierror', 'aiplacement_modgen', get_string('aierror_policy', 'aiplacement_modgen')),
                    'error' => true,
                ];
            }

            // The connected types name the same two structures.
            $structure = in_array($structure, ['theme', 'connected_theme'], true) ? 'theme' : 'weekly';
            $counts = $counts ?? requested_counts::from_prompt((string) $prompt);
            $finalprompt = self::build_prompt((string) $prompt, $structure, $counts, $courseid);

            // Instantiate the generate_text action with required parameters.
            $action = new \core_ai\aiactions\generate_text(
                $contextid,
                $USER->id,
                $finalprompt
            );

            // Process the action through the Manager.
            $response = $aimanager->process_action($action);
            $data = $response->get_response_data();

            // Debug: if response is null or empty, return error.
            if (empty($data)) {
                return [
                    'activities' => [],
                    'template' => get_string('aierror', 'aiplacement_modgen', get_string('aierror_empty', 'aiplacement_modgen')),
                    'error' => true,
                ];
            }

            // Try to decode the provider's generated text as JSON per our schema.
            // Check multiple possible response keys - generatedcontent takes priority for OpenAI.
            $text = $data['generatedcontent'] ?? ($data['generatedtext'] ?? ($data['text'] ?? ($data['content'] ?? '')));

            // If we got no text at all, return error.
            if (empty($text) || !is_string($text)) {
                return [
                    'activities' => [],
                    'template' => get_string('aierror', 'aiplacement_modgen', get_string(
                        'aierror_notext',
                        'aiplacement_modgen',
                        implode(', ', array_keys($data ?? []))
                    )),
                    'error' => true,
                ];
            }

            $jsondecoded = null;
            if (is_string($text)) {
                // First attempt: direct JSON decode.
                $jsondecoded = json_decode($text, true);

                // Early return if successful - avoid unnecessary parsing attempts.
                if (is_array($jsondecoded)) {
                    // Successfully decoded - skip to deep unescape step.
                    $jsondecoded = self::deep_unescape_stringified_json($jsondecoded);
                }

                // Second attempt: extract a JSON object/array from the text if provider added commentary.
                if (!is_array($jsondecoded)) {
                    // Try to find JSON wrapped in code blocks or quoted strings.
                    // phpcs:ignore moodle.Strings.ForbiddenStrings.Found -- matches markdown code-fence backticks, not a shell command.
                    if (preg_match('/```(?:json)?\s*(\{.*\}|\[.*\])\s*```/s', $text, $m)) {
                        $jsondecoded = json_decode($m[1], true);
                    } else if (preg_match('/(\{.*\}|\[.*\])/s', $text, $m)) {
                        $jsondecoded = json_decode($m[1], true);
                    }
                }

                // Third attempt: if still not decoded, try unescaping the entire response first.
                if (!is_array($jsondecoded)) {
                    $unescaped = self::unescape_json_string($text);
                    if ($unescaped !== $text) {
                        $jsondecoded = json_decode($unescaped, true);
                    }
                }

                // Fourth attempt: After successful decode, deeply unescape any stringified JSON within the structure.
                if (is_array($jsondecoded)) {
                    $jsondecoded = self::deep_unescape_stringified_json($jsondecoded);
                }
            }

            // Attempt to normalise nested/stringified JSON that may be embedded in string fields.
            if (is_array($jsondecoded)) {
                $jsondecoded = self::normalize_ai_response($jsondecoded, true);

                // Extract stringified JSON from summary fields that looks like full content.
                $jsondecoded = self::extract_misplaced_content_from_summaries($jsondecoded);

                // Debug logging using Moodle's debugging API (only in developer mode)
                // debugging('AI response: ' . json_encode($jsondecoded), DEBUG_DEVELOPER);.
            }

            if (
                is_array($jsondecoded) && (
                isset($jsondecoded['sections']) || isset($jsondecoded['themes']) || isset($jsondecoded['activities'])
                )
            ) {
                // If theme structure is requested but we have sections, attempt conversion.
                if ($structure === 'theme' && isset($jsondecoded['sections']) && !isset($jsondecoded['themes'])) {
                    $jsondecoded = self::convert_sections_to_themes($jsondecoded);
                }

                // Validate the structure to catch malformed responses.
                $validation = self::validate_module_structure($jsondecoded, $structure);

                if (!$validation['valid']) {
                    // Return error response that will prevent approval.
                    return [
                        $structure === 'theme' ? 'themes' : 'sections' => [],
                        'validation_error' => $validation['error'],
                        'template' => get_string('aierror', 'aiplacement_modgen', $validation['error']),
                        'error' => true,
                    ];
                }

                if ($structure === 'theme') {
                    $jsondecoded = self::blank_theme_summaries($jsondecoded);
                }

                return self::with_count_warning($jsondecoded, $structure, $counts);
            }

            // Debug: JSON decode failed or invalid structure
            // For theme structure, attempt to convert sections to themes before falling back.
            if ($structure === 'theme' && is_array($jsondecoded) && isset($jsondecoded['sections'])) {
                $jsondecoded = self::convert_sections_to_themes($jsondecoded);

                // Validate the converted structure.
                $validation = self::validate_module_structure($jsondecoded, $structure);
                if ($validation['valid']) {
                    $jsondecoded = self::blank_theme_summaries($jsondecoded);
                    return self::with_count_warning($jsondecoded, $structure, $counts);
                }
            }

            // Last resort: wrap generated text into a label
            // For theme structure, still wrap as themes but note this is fallback.
            $revised = $data['revisedprompt'] ?? '';
            $arraykey = $structure === 'theme' ? 'themes' : 'sections';
            return [
                $arraykey => [
                    ['title' => get_string('aigensummary', 'aiplacement_modgen'), 'summary' => $text ?: ''],
                ],
                'template' => $revised ?: get_string('aigeneratedvia_nonjson', 'aiplacement_modgen'),
            ];
        } catch (\Throwable $e) {
            // Fallback: return error info in template.
            return [
                'activities' => [],
                'template' => get_string('aierror', 'aiplacement_modgen', $e->getMessage()),
                'error' => true,
            ];
        }
    }
}
