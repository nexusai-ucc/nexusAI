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
 * Tests for the quiz that exam_activity builds.
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai;

use local_nexusai\local\exam_activity;
use mod_quiz\question\display_options;
use mod_quiz\quiz_settings;

/**
 * Covers the quiz, questions and exam row that exam_activity creates.
 *
 * @covers \local_nexusai\local\exam_activity
 */
final class exam_activity_test extends \advanced_testcase {
    /**
     * A course with 3 units, with a teacher logged in and a student enrolled.
     *
     * @return array{0:\stdClass,1:\stdClass,2:\stdClass} Course, teacher, student.
     */
    private function setup_course(): array {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['numsections' => 3]);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');
        $this->setUser($teacher);
        return [$course, $teacher, $student];
    }

    /**
     * A valid request, with one question of each type.
     *
     * @param array $overrides Values to replace.
     * @return array
     */
    private function request(array $overrides = []): array {
        return $overrides + [
            'section' => 2,
            'name' => 'Parcial 1',
            'intro' => '',
            'visible' => false,
            'timeopen' => 0,
            'timeclose' => time() + DAYSECS,
            'timelimit' => 0,
            'grade' => 10.0,
            'gradepass' => 6.0,
            'attempts' => 1,
            'shuffleanswers' => true,
            'password' => '',
            'reviewmode' => 'afterclose',
            'notifystudents' => true,
            'questions' => [
                $this->question('multiple_choice', 'Which sort is stable?', ['Merge sort', 'Heap sort'], 0, 3),
                $this->question('true_false', 'A stack is FIFO.', [], 1, 2),
                $this->question('open', 'Explain quicksort.', [], -1, 5, 'Divide and conquer.'),
            ],
        ];
    }

    /**
     * One question as the web service receives it.
     *
     * @param string $type Question type.
     * @param string $text Statement.
     * @param array $options Options.
     * @param int $correct Correct option.
     * @param float $mark Mark.
     * @param string $explanation Explanation or model answer.
     * @return array
     */
    private function question(
        string $type,
        string $text,
        array $options,
        int $correct,
        float $mark = 1,
        string $explanation = 'Because.'
    ): array {
        return ['question_type' => $type, 'question' => $text, 'options' => $options, 'correct_index' => $correct,
            'explanation' => $explanation, 'maxmark' => $mark];
    }

    /**
     * Validates and creates an exam.
     *
     * @param \stdClass $course Course.
     * @param array $request Request.
     * @return array With cmid, visible and created, plus the quiz record.
     */
    private function create(\stdClass $course, array $request): array {
        global $DB, $USER;
        $data = exam_activity::validate($course, $request);
        $exam = exam_activity::create($course, (int) $USER->id, \core\uuid::generate(), $data);
        $cm = get_coursemodule_from_id('quiz', $exam['cmid'], $course->id, false, MUST_EXIST);
        $exam['quiz'] = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        return $exam;
    }

    /**
     * The questions of a quiz, in slot order, with their marks.
     *
     * @param int $quizid Quiz id.
     * @return array
     */
    private function slots(int $quizid): array {
        global $DB;
        $sql = "SELECT s.slot, s.maxmark, q.id AS questionid, q.qtype, q.questiontext, q.generalfeedback, qc.contextid
                  FROM {quiz_slots} s
                  JOIN {question_references} r ON r.itemid = s.id AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
                  JOIN {question_versions} v ON v.questionbankentryid = r.questionbankentryid
                  JOIN {question} q ON q.id = v.questionid
                  JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
                  JOIN {question_categories} qc ON qc.id = e.questioncategoryid
                 WHERE s.quizid = ?
              ORDER BY s.slot";
        return array_values($DB->get_records_sql($sql, [$quizid]));
    }

    /**
     * The quiz has the questions, order and marks sent, in the chosen unit, hidden by default.
     */
    public function test_creates_the_quiz_with_its_questions(): void {
        global $DB;
        [$course, $teacher] = $this->setup_course();

        $exam = $this->create($course, $this->request());

        $this->assertTrue($exam['created']);
        $this->assertFalse($exam['visible']);
        $cm = get_fast_modinfo($course->id)->get_cm($exam['cmid']);
        $this->assertSame(2, (int) $cm->sectionnum);
        $this->assertSame('Parcial 1', $cm->name);

        $quiz = $exam['quiz'];
        $this->assertEquals(10, $quiz->sumgrades);
        $this->assertEquals(10, $quiz->grade);
        $this->assertEquals(1, $quiz->attempts);

        $slots = $this->slots($quiz->id);
        $this->assertSame(['multichoice', 'truefalse', 'essay'], array_column($slots, 'qtype'));
        $this->assertEquals([3, 2, 5], array_column($slots, 'maxmark'));
        $context = \context_module::instance($exam['cmid']);
        $this->assertEquals(array_fill(0, 3, $context->id), array_column($slots, 'contextid'));
        $this->assertSame(['Because.', 'Because.', ''], array_column($slots, 'generalfeedback'));
        $graderinfo = $DB->get_field('qtype_essay_options', 'graderinfo', ['questionid' => $slots[2]->questionid]);
        $this->assertSame('Divide and conquer.', $graderinfo);

        $row = $DB->get_record(exam_activity::TABLE, ['cmid' => $exam['cmid']], '*', MUST_EXIST);
        $this->assertEquals($teacher->id, $row->userid);
        $this->assertEquals(1, $row->notifystudents);
        $this->assertNull($row->timenotified);
        $this->assertEquals($quiz->timeclose, $row->examdate);
        $this->assertArrayNotHasKey('password', json_decode($row->params, true));
        $this->assertArrayNotHasKey('questions', json_decode($row->params, true));
    }

    /**
     * Each review mode sets when students see their attempt, marks and answers.
     */
    public function test_review_modes(): void {
        [$course] = $this->setup_course();
        // Even with immediate feedback as the site's default behaviour, nothing shows during the attempt.
        set_config('preferredbehaviour', 'immediatefeedback', 'quiz');
        $expected = [
            'afterclose' => display_options::AFTER_CLOSE,
            'immediately' => display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN
                | display_options::AFTER_CLOSE,
            'never' => 0,
        ];

        foreach ($expected as $mode => $bits) {
            $quiz = $this->create($course, $this->request(['reviewmode' => $mode]))['quiz'];
            $this->assertSame('immediatefeedback', $quiz->preferredbehaviour);
            foreach (['reviewmarks', 'reviewcorrectness', 'reviewrightanswer', 'reviewgeneralfeedback'] as $field) {
                $this->assertSame($bits, (int) $quiz->$field, "$mode $field");
            }
            $this->assertSame($bits | display_options::DURING, (int) $quiz->reviewattempt, $mode);
            $this->assertSame($bits | display_options::DURING, (int) $quiz->reviewmaxmarks, $mode);
        }
    }

    /**
     * Plain text stays text: HTML is not interpreted and nothing is lost.
     */
    public function test_text_is_stored_as_plain_text(): void {
        [$course] = $this->setup_course();
        $text = "si a<b y b>c & \"d\"\n<script>alert(1)</script> \\(x<y\\) &#60;";
        $expected = 'si a&lt;b y b&gt;c &amp; &quot;d&quot;<br />&lt;script&gt;alert(1)&lt;/script&gt; \\(x&lt;y\\) &amp;#60;';

        $exam = $this->create($course, $this->request([
            'intro' => $text,
            'questions' => [$this->question('multiple_choice', $text, [$text, '0'], 1, 1, $text)],
        ]));

        global $DB;
        $this->assertSame($expected, $exam['quiz']->intro);
        $slot = $this->slots($exam['quiz']->id)[0];
        $this->assertSame($expected, $slot->questiontext);
        $this->assertSame($expected, $slot->generalfeedback);
        $answers = array_values($DB->get_records('question_answers', ['question' => $slot->questionid], 'id'));
        $this->assertSame([$expected, '0'], array_column($answers, 'answer'));
        $shown = format_text($slot->questiontext, FORMAT_HTML, ['context' => \context_course::instance($course->id)]);
        $this->assertStringNotContainsString('<script', $shown);
        $this->assertStringContainsString('a&lt;b', $shown);
    }

    /**
     * Indented code keeps its indentation; spaces inside a line stay as they are.
     */
    public function test_leading_indentation_is_kept(): void {
        [$course] = $this->setup_course();
        $text = "def f(x):\r\n    if x:\n\treturn \\(a + b\\)";
        $expected = 'def f(x):<br />' . str_repeat('&nbsp;', 4) . 'if x:<br />' . str_repeat('&nbsp;', 4)
            . 'return \\(a + b\\)';

        $exam = $this->create($course, $this->request([
            'questions' => [$this->question('open', $text, [], -1)],
        ]));

        $this->assertSame($expected, $this->slots($exam['quiz']->id)[0]->questiontext);
    }

    /**
     * With a weighted mean in the gradebook, the exam counts in the course total.
     */
    public function test_the_exam_has_weight_in_a_weighted_mean(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        [$course] = $this->setup_course();
        $category = \grade_category::fetch_course_category($course->id);
        $category->aggregation = GRADE_AGGREGATE_WEIGHTED_MEAN;
        $category->update();

        $exam = $this->create($course, $this->request());

        $item = \grade_item::fetch(['courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
            'iteminstance' => $exam['quiz']->id]);
        $this->assertEquals(1, $item->aggregationcoef);
    }

    /**
     * In a hidden unit the exam is reported as not visible, also when the request is repeated.
     */
    public function test_an_exam_in_a_hidden_unit_is_not_visible(): void {
        global $DB, $USER;
        [$course] = $this->setup_course();
        $hide = static function (int $section) use ($course, $DB): void {
            $DB->set_field('course_sections', 'visible', 0, ['course' => $course->id, 'section' => $section]);
            rebuild_course_cache($course->id, true);
        };
        $shownid = \core\uuid::generate();
        $data = exam_activity::validate($course, $this->request(['visible' => true, 'section' => 1]));
        $this->assertTrue(exam_activity::create($course, (int) $USER->id, $shownid, $data)['visible']);
        $hide(1);
        $hide(2);

        $exam = $this->create($course, $this->request(['visible' => true]));

        $this->assertFalse($exam['visible']);
        $this->assertFalse(exam_activity::find((int) $course->id, (int) $USER->id, $shownid)['visible']);
    }

    /**
     * A student takes the visible exam: the automatic marks reach the gradebook once the essay is graded.
     */
    public function test_student_takes_the_exam_and_the_essay_waits_for_grading(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        [$course, , $student] = $this->setup_course();
        $request = $this->request(['visible' => true]);
        $auto = $this->create($course, ['questions' => array_slice($request['questions'], 0, 2)] + $request);
        $open = $this->create($course, $request);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');

        $this->setUser($student);
        $attempts = [];
        foreach ([$auto, $open] as $exam) {
            $quizobj = quiz_settings::create($exam['quiz']->id, $student->id);
            $this->assertTrue(get_fast_modinfo($course->id)->get_cm($exam['cmid'])->uservisible);
            $this->assertSame([], $quizobj->get_access_manager(time())->prevent_access());
            $attempt = $generator->create_attempt($exam['quiz']->id, $student->id);
            $responses = [1 => 'Merge sort', 2 => 'False'];
            if ($exam === $open) {
                $responses[3] = 'It partitions around a pivot.';
            }
            $generator->submit_responses($attempt->id, $responses, false, true);
            $attempts[] = \mod_quiz\quiz_attempt::create($attempt->id);
        }

        $grade = function (array $exam) use ($course, $student) {
            $grades = grade_get_grades($course->id, 'mod', 'quiz', $exam['quiz']->id, $student->id);
            return $grades->items[0]->grades[$student->id]->grade;
        };
        $this->assertEquals(10, $grade($auto));
        $this->assertNull($attempts[1]->get_sum_marks());
        $this->assertTrue($attempts[1]->requires_manual_grading());
        $this->assertNull($grade($open));
        $items = grade_get_grades($course->id, 'mod', 'quiz', $auto['quiz']->id);
        $this->assertEquals(6, $items->items[0]->gradepass);
    }

    /**
     * Invalid requests are rejected with their own message.
     */
    public function test_rejects_invalid_requests(): void {
        [$course] = $this->setup_course();
        $one = fn(...$args) => ['questions' => [$this->question(...$args)]];
        $cases = [
            ['examnoquestions', ['questions' => []]],
            ['examtoomanyquestions', ['questions' => array_fill(0, 21, $this->question('open', 'x', [], -1))]],
            ['examquestionempty', $one('open', '  ', [], -1)],
            ['examoptionsfew', $one('multiple_choice', 'q', ['a'], 0)],
            ['examoptionempty', $one('multiple_choice', 'q', ['a', ' '], 0)],
            ['examcorrectinvalid', $one('multiple_choice', 'q', ['a', 'b'], 2)],
            ['examcorrectinvalid', $one('multiple_choice', 'q', ['a', 'b'], -1)],
            ['examcorrectinvalid', $one('true_false', 'q', [], 2)],
            ['examtypeinvalid', $one('matching', 'q', [], 0)],
            ['exammarkinvalid', $one('open', 'q', [], -1, 0)],
            ['exammarkinvalid', $one('open', 'q', [], -1, 100000)],
            ['examnameinvalid', ['name' => ' ']],
            ['examnameinvalid', ['name' => str_repeat('x', 256)]],
            ['examnameinvalid', ['name' => '<b>x</b>']],
            ['examsectioninvalid', ['section' => 9]],
            ['examsectioninvalid', ['section' => -1]],
            ['examtimeinvalid', ['timelimit' => -1]],
            ['examcloseinvalid', ['timeopen' => time() + HOURSECS, 'timeclose' => time() + HOURSECS]],
            ['examclosepast', ['timeclose' => time() - 10]],
            ['examafterclosenoclose', ['timeclose' => 0]],
            ['examreviewinvalid', ['reviewmode' => 'sometimes']],
            ['examgradeinvalid', ['grade' => 0.0]],
            ['examgradepassinvalid', ['gradepass' => 11.0]],
            ['examattemptsinvalid', ['attempts' => 11]],
            ['exampasswordtoolong', ['password' => str_repeat('x', 256)]],
        ];

        foreach ($cases as [$code, $overrides]) {
            try {
                exam_activity::validate($course, $this->request($overrides));
                $this->fail("Expected $code.");
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
                $this->assertStringNotContainsString('[[', $e->getMessage());
            }
        }
    }

    /**
     * If a question fails, neither the quiz, its questions nor the exam row remain.
     */
    public function test_a_failing_question_leaves_nothing(): void {
        global $DB, $USER;
        $this->preventResetByRollback();
        [$course] = $this->setup_course();
        $request = $this->request();
        // Skips validate() on purpose: Moodle itself refuses a choice with one option, after the first question.
        $request['questions'][1] = $this->question('multiple_choice', 'q', ['only'], 0);
        $tables = ['quiz', 'course_modules', 'question', 'question_bank_entries', 'quiz_slots', 'grade_items',
            exam_activity::TABLE];
        $count = static fn() => array_map(static fn($table) => $DB->count_records($table), $tables);
        $before = $count();

        try {
            exam_activity::create($course, (int) $USER->id, \core\uuid::generate(), $request);
            $this->fail('Expected the question to fail.');
        } catch (\moodle_exception $e) {
            $this->assertFalse($DB->is_transaction_started());
        }

        $this->assertSame($before, $count());
        $this->assertSame([], get_fast_modinfo($course->id)->get_instances_of('quiz'));
    }

    /**
     * A second request with the same id that gets past the lookup ends with the first exam, not another one.
     */
    public function test_a_simultaneous_request_does_not_create_a_second_quiz(): void {
        global $DB, $USER;
        $this->preventResetByRollback();
        [$course] = $this->setup_course();
        $data = exam_activity::validate($course, $this->request());
        $requestid = \core\uuid::generate();

        $first = exam_activity::create($course, (int) $USER->id, $requestid, $data);
        $second = exam_activity::create($course, (int) $USER->id, $requestid, $data);

        $this->assertSame($first['cmid'], $second['cmid']);
        $this->assertFalse($second['created']);
        $this->assertSame(1, $DB->count_records('quiz'));
        $this->assertSame(1, $DB->count_records(exam_activity::TABLE));
        $this->assertCount(1, get_fast_modinfo($course->id)->get_instances_of('quiz'));
    }
}
