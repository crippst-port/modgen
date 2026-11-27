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

namespace aiplacement_modgen\local;

/**
 * How many weeks and themes a generation was asked for, and whether the reply has them.
 *
 * Read from what the user typed ("12 weeks", "three themes with 4 weeks in each") or from a CSV
 * structure. The AI is told these numbers, and its reply is checked against them: a model asked for
 * a long structure in one go often stops early, and that must not reach the preview unnoticed.
 *
 * @package     aiplacement_modgen
 * @copyright   2026 Tom Cripps <tom.cripps@port.ac.uk>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class requested_counts {
    /** @var int Most weeks taken from a request: a year of teaching. */
    public const MAX_WEEKS = 52;

    /** @var int Fewest themes taken from a request: one theme is not a themed module. */
    public const MIN_THEMES = 2;

    /** @var int Most themes taken from a request. */
    public const MAX_THEMES = 20;

    /** @var string Pattern for the word weeks after a number: "12 weeks", "10-week". */
    private const WEEKS = '[\s-]*weeks?\b';

    /** @var array<string, int> Numbers written as words. */
    private const WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
        'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13,
        'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
        'nineteen' => 19, 'twenty' => 20, 'dozen' => 12, 'a dozen' => 12,
    ];

    /**
     * Constructor.
     *
     * @param int|null $weeks Weeks in all, if asked for
     * @param int|null $themes Themes, if asked for
     * @param int|null $weekspertheme Weeks in each theme, if asked for
     */
    public function __construct(
        /** @var int|null Weeks in all, if asked for. */
        public readonly ?int $weeks = null,
        /** @var int|null Themes, if asked for. */
        public readonly ?int $themes = null,
        /** @var int|null Weeks in each theme, if asked for. */
        public readonly ?int $weekspertheme = null
    ) {
    }

    /**
     * The counts in what the user typed.
     *
     * "4 weeks in each theme" and "each theme has 4 weeks" are weeks per theme; any other "N weeks"
     * is the total. A themed request with a total that divides evenly by its themes is read as that
     * many weeks per theme.
     *
     * @param string $text The user's request
     * @return self
     */
    public static function from_prompt(string $text): self {
        $weekspertheme = self::take_weeks_per_theme($text);
        $themes = self::find($text, '[\s-]*(?:themes?|themed\s+sections?|theme\s+groups?)\b', self::MIN_THEMES, self::MAX_THEMES);
        $weeks = self::find($text, self::WEEKS, 1, self::MAX_WEEKS);
        if ($themes === null) {
            return new self($weeks, null, $weekspertheme);
        }

        // A total that splits evenly gives the weeks in each theme, and the weeks in each give the total.
        if ($weekspertheme === null && $weeks !== null && $weeks % $themes === 0) {
            $weekspertheme = intdiv($weeks, $themes);
        }
        if ($weeks === null && $weekspertheme !== null) {
            $weeks = $themes * $weekspertheme;
        }
        return new self($weeks, $themes, $weekspertheme);
    }

    /**
     * Weeks in each theme, taken out of the text so they are not read as the total as well.
     *
     * "12 weeks: 3 themes with 4 weeks each" leaves "12 weeks: 3 themes with" to read the rest from.
     *
     * @param string $text The user's request, changed in place
     * @return int|null
     */
    private static function take_weeks_per_theme(string &$text): ?int {
        $number = self::number();
        $weeks = self::WEEKS;
        $patterns = [
            "/\\b{$number}{$weeks}\\s+(?:in|per|for|within)\\s+(?:each|every|a|the)?\\s*themes?\\b/i",
            "/\\b{$number}{$weeks}\\s+(?:in\\s+)?(?:each|every|apiece)\\b/i",
            "/\\b(?:each|every|per)\\s+theme\\s+(?:has|having|with|of|containing|contains|covering|covers|lasting|lasts|"
                . "spanning|spans|is)?\\s*{$number}{$weeks}/i",
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $text = preg_replace($pattern, ' ', $text, 1);
                return self::in_range(self::to_int($m[1]), 1, self::MAX_WEEKS);
            }
        }
        return null;
    }

    /**
     * The first number followed by $after, if it is within the range.
     *
     * @param string $text Text to search
     * @param string $after Pattern for what follows the number
     * @param int $min Smallest allowed
     * @param int $max Largest allowed
     * @return int|null
     */
    private static function find(string $text, string $after, int $min, int $max): ?int {
        if (!preg_match('/\b' . self::number() . $after . '/i', $text, $m)) {
            return null;
        }
        return self::in_range(self::to_int($m[1]), $min, $max);
    }

    /**
     * Pattern for a number in digits or words, captured.
     *
     * @return string
     */
    private static function number(): string {
        return '(\d{1,2}|' . implode('|', array_map(fn($word) => preg_quote($word, '/'), array_keys(self::WORDS))) . ')';
    }

    /**
     * The counts a CSV structure fixes.
     *
     * @param array $structure Parsed CSV: 'themes' with 'weeks', or 'sections'
     * @return self
     */
    public static function from_structure(array $structure): self {
        if (!empty($structure['themes']) && is_array($structure['themes'])) {
            $perthemes = [];
            foreach ($structure['themes'] as $theme) {
                $perthemes[] = is_array($theme['weeks'] ?? null) ? count($theme['weeks']) : 0;
            }
            $sameeach = count(array_unique($perthemes)) === 1 ? reset($perthemes) : null;
            return new self(array_sum($perthemes), count($perthemes), $sameeach ?: null);
        }
        if (!empty($structure['sections']) && is_array($structure['sections'])) {
            return new self(count($structure['sections']));
        }
        return new self();
    }

    /**
     * Whether anything was asked for.
     *
     * @return bool
     */
    public function any(): bool {
        return $this->weeks !== null || $this->themes !== null || $this->weekspertheme !== null;
    }

    /**
     * How the reply differs from what was asked for, for the user to see; null when it doesn't.
     *
     * @param array $structure The decoded reply: 'sections', or 'themes' with 'weeks'
     * @param string $structuretype 'theme' or 'weekly'
     * @return string|null
     */
    public function shortfall(array $structure, string $structuretype): ?string {
        if ($structuretype === 'theme') {
            return $this->theme_shortfall(is_array($structure['themes'] ?? null) ? $structure['themes'] : []);
        }
        $sections = is_array($structure['sections'] ?? null) ? count($structure['sections']) : 0;
        return $this->weeks !== null && $sections !== $this->weeks ? self::difference('weeks', $this->weeks, $sections) : null;
    }

    /**
     * How a themed reply differs: the number of themes first, then the weeks in all, then the weeks in each.
     *
     * @param array $themes The reply's themes
     * @return string|null
     */
    private function theme_shortfall(array $themes): ?string {
        $perthemes = array_map(fn($theme) => is_array($theme['weeks'] ?? null) ? count($theme['weeks']) : 0, $themes);
        if ($this->themes !== null && count($themes) !== $this->themes) {
            return self::difference('themes', $this->themes, count($themes));
        }
        if ($this->weeks !== null && array_sum($perthemes) !== $this->weeks) {
            return self::difference('weeks', $this->weeks, array_sum($perthemes));
        }
        if ($this->weekspertheme !== null && array_diff($perthemes, [$this->weekspertheme])) {
            return get_string('aicountuneven', 'aiplacement_modgen', $this->weekspertheme);
        }
        return null;
    }

    /**
     * "You asked for 12 weeks; the AI returned 4."
     *
     * @param string $what 'weeks' or 'themes'
     * @param int $asked Number asked for
     * @param int $got Number returned
     * @return string
     */
    private static function difference(string $what, int $asked, int $got): string {
        return get_string('aicountdiffers', 'aiplacement_modgen', (object) [
            'asked' => self::amount($what, $asked),
            'got' => self::amount($what, $got),
        ]);
    }

    /**
     * "1 week", "4 weeks", "3 themes".
     *
     * @param string $what 'weeks' or 'themes'
     * @param int $count Count
     * @return string
     */
    private static function amount(string $what, int $count): string {
        $id = $count === 1 ? ($what === 'themes' ? 'aicounttheme' : 'aicountweek') : 'aicount' . $what;
        return get_string($id, 'aiplacement_modgen', $count);
    }

    /**
     * A number from digits or a word.
     *
     * @param string $token Matched number
     * @return int
     */
    private static function to_int(string $token): int {
        $token = strtolower(preg_replace('/\s+/', ' ', trim($token)));
        return ctype_digit($token) ? (int) $token : (self::WORDS[$token] ?? 0);
    }

    /**
     * The number when it is within the range, otherwise null.
     *
     * @param int $value Number
     * @param int $min Smallest allowed
     * @param int $max Largest allowed
     * @return int|null
     */
    private static function in_range(int $value, int $min, int $max): ?int {
        return $value >= $min && $value <= $max ? $value : null;
    }
}
