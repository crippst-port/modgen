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

namespace aiplacement_modgen;

use aiplacement_modgen\local\requested_counts;

/**
 * Reading how many weeks and themes were asked for, and checking a reply against it.
 *
 * @package     aiplacement_modgen
 * @category    test
 * @copyright   2026 Tom Cripps <tom.cripps@port.ac.uk>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiplacement_modgen\local\requested_counts
 */
final class requested_counts_test extends \advanced_testcase {
    /**
     * Requests and the counts in them: [weeks, themes, weeks per theme].
     *
     * @return array
     */
    public static function prompt_provider(): array {
        return [
            'weeks' => ['12 weeks of information about rivers', [12, null, null]],
            'one week' => ['1 week on safety', [1, null, null]],
            'hyphenated' => ['A 10-week module on rivers', [10, null, null]],
            'word' => ['twelve weeks on rivers', [12, null, null]],
            'capitalised word' => ['Eight weeks on rivers', [8, null, null]],
            'a dozen' => ['A dozen weeks on rivers', [12, null, null]],
            'longest' => ['52 weeks', [52, null, null]],
            'too long' => ['60 weeks', [null, null, null]],
            'nothing' => ['A module on rivers', [null, null, null]],
            'themes' => ['Make 5 themes', [null, 5, null]],
            'theme groups' => ['Use 3 theme groups', [null, 3, null]],
            'themed sections' => ['12 themed sections', [null, 12, null]],
            'most themes' => ['20 themes', [null, 20, null]],
            'one theme' => ['1 theme', [null, null, null]],
            'too many themes' => ['21 themes', [null, null, null]],
            'themes as a word' => ['three themes about rivers', [null, 3, null]],
            'weeks in each' => ['Three themes with 2 weeks in each', [6, 3, 2]],
            'weeks in each theme' => ['4 themes with 3 weeks in each theme', [12, 4, 3]],
            'weeks per theme' => ['5 weeks per theme, 3 themes', [15, 3, 5]],
            'each theme has' => ['each theme has four weeks, five themes', [20, 5, 4]],
            'weeks each' => ['2 themes of 6 weeks each', [12, 2, 6]],
            'total split evenly' => ['3 themes, 12 weeks', [12, 3, 4]],
            'total not even' => ['3 themes, 10 weeks', [10, 3, null]],
            'total and per theme' => ['12 weeks: 3 themes with 4 weeks each', [12, 3, 4]],
            'per theme only' => ['4 weeks in each theme', [null, null, 4]],
        ];
    }

    /**
     * Counts read from what the user typed.
     *
     * @dataProvider prompt_provider
     * @param string $prompt Request.
     * @param array $expected [weeks, themes, weeks per theme].
     */
    public function test_counts_are_read_from_the_request(string $prompt, array $expected): void {
        $counts = requested_counts::from_prompt($prompt);

        $this->assertSame($expected, [$counts->weeks, $counts->themes, $counts->weekspertheme]);
        $this->assertSame($expected !== [null, null, null], $counts->any());
    }

    public function test_a_themed_file_fixes_its_counts(): void {
        $even = requested_counts::from_structure(['themes' => [
            ['title' => 'A', 'weeks' => [['title' => '1'], ['title' => '2']]],
            ['title' => 'B', 'weeks' => [['title' => '3'], ['title' => '4']]],
        ]]);
        $uneven = requested_counts::from_structure(['themes' => [
            ['title' => 'A', 'weeks' => [['title' => '1'], ['title' => '2']]],
            ['title' => 'B', 'weeks' => [['title' => '3']]],
        ]]);

        $this->assertSame([4, 2, 2], [$even->weeks, $even->themes, $even->weekspertheme]);
        $this->assertSame([3, 2, null], [$uneven->weeks, $uneven->themes, $uneven->weekspertheme]);
    }

    public function test_a_weekly_file_fixes_its_weeks(): void {
        $counts = requested_counts::from_structure(['sections' => [['title' => '1'], ['title' => '2'], ['title' => '3']]]);

        $this->assertSame([3, null, null], [$counts->weeks, $counts->themes, $counts->weekspertheme]);
        $this->assertFalse(requested_counts::from_structure([])->any());
    }

    /**
     * A weekly reply with this many sections.
     *
     * @param int $count Sections.
     * @return array
     */
    private function weeks(int $count): array {
        return ['sections' => array_fill(0, $count, ['title' => 'Week'])];
    }

    /**
     * A themed reply: one theme per entry, with that many weeks.
     *
     * @param int ...$weeks Weeks in each theme.
     * @return array
     */
    private function themes(int ...$weeks): array {
        return ['themes' => array_map(fn($n) => ['title' => 'Theme', 'weeks' => array_fill(0, $n, ['title' => 'Week'])], $weeks)];
    }

    public function test_a_short_weekly_reply_is_reported(): void {
        $counts = new requested_counts(12);

        $this->assertSame(
            get_string('aicountdiffers', 'aiplacement_modgen', (object) ['asked' => '12 weeks', 'got' => '4 weeks']),
            $counts->shortfall($this->weeks(4), 'weekly')
        );
        $this->assertNull($counts->shortfall($this->weeks(12), 'weekly'));
    }

    public function test_one_week_is_singular(): void {
        $this->assertSame(
            get_string('aicountdiffers', 'aiplacement_modgen', (object) ['asked' => '2 weeks', 'got' => '1 week']),
            (new requested_counts(2))->shortfall($this->weeks(1), 'weekly')
        );
    }

    public function test_nothing_asked_for_is_never_a_shortfall(): void {
        $counts = new requested_counts();

        $this->assertNull($counts->shortfall($this->weeks(3), 'weekly'));
        $this->assertNull($counts->shortfall($this->themes(1, 5), 'theme'));
    }

    public function test_a_themed_reply_is_checked_for_themes_weeks_and_weeks_per_theme(): void {
        $counts = new requested_counts(6, 3, 2);

        $this->assertNull($counts->shortfall($this->themes(2, 2, 2), 'theme'));
        $this->assertSame(
            get_string('aicountdiffers', 'aiplacement_modgen', (object) ['asked' => '3 themes', 'got' => '2 themes']),
            $counts->shortfall($this->themes(3, 3), 'theme')
        );
        $this->assertSame(
            get_string('aicountdiffers', 'aiplacement_modgen', (object) ['asked' => '6 weeks', 'got' => '4 weeks']),
            $counts->shortfall($this->themes(2, 1, 1), 'theme')
        );
        $this->assertSame(
            get_string('aicountuneven', 'aiplacement_modgen', 2),
            $counts->shortfall($this->themes(1, 3, 2), 'theme'),
            'The right total, but not 2 in each theme.'
        );
    }

    public function test_a_themed_reply_with_only_a_total_asked_for(): void {
        $counts = new requested_counts(10, 3);

        $this->assertNull($counts->shortfall($this->themes(4, 3, 3), 'theme'), 'Any split of the 10 weeks will do.');
        $this->assertNotNull($counts->shortfall($this->themes(3, 3, 3), 'theme'));
    }
}
