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
 * Creates the Moodle quiz for an exam built in NexusAI (DOC-D10).
 *
 * The teacher reviews the generated questions in NexusAI and this class turns
 * them into a native quiz, with its questions in the quiz's own question bank.
 * Taking, marking and grading it is all Moodle.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\local;

/**
 * Validates an exam request and creates the quiz behind it.
 */
class exam_activity {
    /** @var string Table with one row per exam created. */
    const TABLE = 'local_nexusai_exams';

    /** @var int Most questions an exam can have. */
    const MAX_QUESTIONS = 20;

    /** @var int Highest mark of a single question (the database holds five integer digits in total). */
    const MAX_QUESTION_MARK = 1000;

    /** @var int Highest maximum grade of the exam. */
    const MAX_GRADE = 10000;

    /** @var int Most attempts that can be set (0 means unlimited). */
    const MAX_ATTEMPTS = 10;

    /** @var string[] Accepted review modes. */
    const REVIEW_MODES = ['afterclose', 'immediately', 'never'];

    /**
     * Checks that the current user may create a quiz with questions in the course.
     *
     * @param \stdClass $course  Course record.
     * @param bool      $visible Whether the quiz will be visible to students.
     * @throws \required_capability_exception Without any of the permissions.
     * @throws \moodle_exception If the Quiz activity is disabled on the site.
     */
    public static function require_can_create(\stdClass $course, bool $visible): void {
        global $DB;

        $context = \context_course::instance($course->id);
        require_capability('moodle/course:manageactivities', $context);
        require_capability('mod/quiz:addinstance', $context);
        require_capability('moodle/question:add', $context);
        if (!$visible) {
            require_capability('moodle/course:activityvisibility', $context);
        }
        if (!$DB->record_exists('modules', ['name' => 'quiz', 'visible' => 1])) {
            throw new \moodle_exception('examquizdisabled', 'local_nexusai');
        }
    }

    /**
     * The exam already created for this request, if its quiz still exists.
     *
     * @param int    $courseid  Course id.
     * @param int    $userid    User asking.
     * @param string $requestid UUID of the request.
     * @return array|null With cmid, visible and created (false), or null if there is none.
     * @throws \moodle_exception If the request id belongs to another user or course.
     */
    public static function find(int $courseid, int $userid, string $requestid): ?array {
        global $DB;

        $row = $DB->get_record(self::TABLE, ['uuid' => $requestid]);
        if (!$row) {
            return null;
        }
        if ((int) $row->courseid !== $courseid || (int) $row->userid !== $userid) {
            throw new \moodle_exception('examrequestused', 'local_nexusai');
        }
        $cm = self::live_quiz_module((int) $row->cmid, $courseid);
        return $cm ? ['cmid' => (int) $cm->id, 'visible' => (bool) $cm->visible, 'created' => false] : null;
    }

    /**
     * Validates the settings and questions of a request.
     *
     * @param \stdClass $course Course record.
     * @param array     $data   Parameters of the web service, already type-checked.
     * @return array The same data, trimmed and normalised.
     * @throws \moodle_exception With a message for the teacher on the first problem found.
     */
    public static function validate(\stdClass $course, array $data): array {
        $data['name'] = trim($data['name']);
        // Activity names are plain text in Moodle: refuse instead of silently dropping characters.
        if (
            $data['name'] === '' || \core_text::strlen($data['name']) > 255
                || clean_param($data['name'], PARAM_TEXT) !== $data['name']
        ) {
            self::fail('examnameinvalid');
        }

        $listed = get_fast_modinfo($course)->get_listed_section_info_all();
        if (!array_key_exists($data['section'], $listed)) {
            self::fail('examsectioninvalid');
        }

        $open = $data['timeopen'];
        $close = $data['timeclose'];
        if ($open < 0 || $close < 0 || $data['timelimit'] < 0) {
            self::fail('examtimeinvalid');
        }
        if (!in_array($data['reviewmode'], self::REVIEW_MODES, true)) {
            self::fail('examreviewinvalid');
        }
        if ($data['reviewmode'] === 'afterclose' && !$close) {
            self::fail('examafterclosenoclose');
        }
        if ($close && $open && $close <= $open) {
            self::fail('examcloseinvalid');
        }
        if ($close && $close <= time()) {
            self::fail('examclosepast');
        }
        if ($data['grade'] <= 0 || $data['grade'] > self::MAX_GRADE) {
            self::fail('examgradeinvalid', self::MAX_GRADE);
        }
        if ($data['gradepass'] < 0 || $data['gradepass'] > $data['grade']) {
            self::fail('examgradepassinvalid');
        }
        if ($data['attempts'] < 0 || $data['attempts'] > self::MAX_ATTEMPTS) {
            self::fail('examattemptsinvalid', self::MAX_ATTEMPTS);
        }
        $data['password'] = trim($data['password']);
        if (\core_text::strlen($data['password']) > 255) {
            self::fail('exampasswordtoolong');
        }

        if (!$data['questions']) {
            self::fail('examnoquestions');
        }
        if (count($data['questions']) > self::MAX_QUESTIONS) {
            self::fail('examtoomanyquestions', self::MAX_QUESTIONS);
        }
        $questions = [];
        foreach (array_values($data['questions']) as $index => $question) {
            $questions[] = self::validate_question($question, $index + 1);
        }
        $data['questions'] = $questions;

        return $data;
    }

    /**
     * Creates the quiz, its questions and the exam row, all or nothing.
     *
     * Call require_can_create() and validate() first.
     *
     * @param \stdClass $course    Course record.
     * @param int       $userid    Teacher creating the exam.
     * @param string    $requestid UUID of the request.
     * @param array     $data      Output of validate().
     * @return array With cmid, visible and created.
     */
    public static function create(\stdClass $course, int $userid, string $requestid, array $data): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');

        $nested = $DB->is_transaction_started();
        $transaction = $DB->start_delegated_transaction();
        try {
            // A previous exam of this request whose quiz was deleted frees the request id.
            $old = $DB->get_record(self::TABLE, ['uuid' => $requestid, 'userid' => $userid, 'courseid' => $course->id]);
            if ($old && !self::live_quiz_module((int) $old->cmid, (int) $course->id)) {
                $DB->delete_records(self::TABLE, ['id' => $old->id]);
            }

            // Inserted first: the unique uuid makes a simultaneous identical request wait here and fail.
            $rowid = $DB->insert_record(self::TABLE, (object) [
                'uuid' => $requestid,
                'courseid' => $course->id,
                'userid' => $userid,
                'params' => json_encode(self::settings_to_store($data)),
                'examdate' => $data['timeopen'] ?: ($data['timeclose'] ?: null),
                'notifystudents' => $data['notifystudents'] ? 1 : 0,
                'timecreated' => time(),
            ]);

            $cmid = self::create_quiz($course, $data);
            self::add_questions($course, $cmid, $data);
            $DB->set_field(self::TABLE, 'cmid', $cmid, ['id' => $rowid]);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                // Core leaves its own nested transactions open when it throws, and then
                // rollback() undoes nothing until the request ends. Undo it here.
                if ($nested) {
                    $transaction->rollback($e);
                }
                $DB->force_transaction_rollback();
                self::discard_caches((int) $course->id);
                throw $e;
            } catch (\dml_write_exception $writeerror) {
                // Another request with the same id got there first: answer with its exam.
                $existing = $nested ? null : self::find((int) $course->id, $userid, $requestid);
                if ($existing) {
                    return $existing;
                }
                throw $writeerror;
            }
        }

        $visible = (bool) self::live_quiz_module($cmid, (int) $course->id)->visible;
        return ['cmid' => $cmid, 'visible' => $visible, 'created' => true];
    }

    /**
     * Discards what was cached inside a transaction that has been rolled back.
     *
     * @param int $courseid Course id.
     */
    private static function discard_caches(int $courseid): void {
        global $DB;

        // The rollback also takes {course}.cacherev back, so the course cache built inside the transaction, which lists a
        // quiz that does not exist, would still look current. The new revision has to be past any used in there.
        $cacherev = (int) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
        $DB->set_field('course', 'cacherev', max($cacherev, time()) + 100, ['id' => $courseid]);
        rebuild_course_cache($courseid, true);
        // A grade category created in there may be cached too.
        \cache_helper::purge_by_event('changesingradecategories');
    }

    /**
     * Stops with a translated error.
     *
     * @param string $code String identifier in this plugin.
     * @param mixed  $a    Placeholder of the string.
     * @throws \moodle_exception Always.
     */
    private static function fail(string $code, $a = null): void {
        throw new \moodle_exception($code, 'local_nexusai', '', $a);
    }

    /**
     * Validates one question.
     *
     * @param array $question Question as received.
     * @param int   $number   Position in the exam, starting at 1, for the messages.
     * @return array Normalised question.
     */
    private static function validate_question(array $question, int $number): array {
        $type = $question['question_type'];
        if (!in_array($type, ['multiple_choice', 'true_false', 'open'], true)) {
            self::fail('examtypeinvalid', $number);
        }
        $text = trim($question['question']);
        if ($text === '') {
            self::fail('examquestionempty', $number);
        }
        $mark = round((float) $question['maxmark'], 5);
        if ($mark <= 0 || $mark > self::MAX_QUESTION_MARK) {
            self::fail('exammarkinvalid', (object) ['number' => $number, 'max' => self::MAX_QUESTION_MARK]);
        }

        $options = [];
        $correct = (int) $question['correct_index'];
        if ($type === 'multiple_choice') {
            $options = array_map('trim', array_values($question['options']));
            if (count($options) < 2) {
                self::fail('examoptionsfew', $number);
            }
            if (in_array('', $options, true)) {
                self::fail('examoptionempty', $number);
            }
            if ($correct < 0 || $correct >= count($options)) {
                self::fail('examcorrectinvalid', $number);
            }
        } else if ($type === 'true_false' && $correct !== 0 && $correct !== 1) {
            self::fail('examcorrectinvalid', $number);
        }

        return [
            'question_type' => $type,
            'question' => $text,
            'options' => $options,
            'correct_index' => $correct,
            'explanation' => trim($question['explanation']),
            'maxmark' => $mark,
        ];
    }

    /**
     * What is kept about the exam: its settings, without the password or the questions.
     *
     * @param array $data Output of validate().
     * @return array
     */
    private static function settings_to_store(array $data): array {
        $keys = ['section', 'visible', 'timeopen', 'timeclose', 'timelimit', 'grade', 'gradepass',
            'attempts', 'shuffleanswers', 'reviewmode'];
        return array_intersect_key($data, array_flip($keys)) + ['numquestions' => count($data['questions'])];
    }

    /**
     * The course module of a quiz that exists and is not being deleted.
     *
     * @param int $cmid     Course module id.
     * @param int $courseid Course id.
     * @return \stdClass|null Record with id and visible (0 if the activity or its section is hidden).
     */
    private static function live_quiz_module(int $cmid, int $courseid): ?\stdClass {
        global $DB;
        $sql = "SELECT cm.id, cm.visible * cs.visible AS visible
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                  JOIN {course_sections} cs ON cs.id = cm.section
                 WHERE cm.id = :cmid AND cm.course = :courseid AND cm.deletioninprogress = 0";
        return $DB->get_record_sql($sql, ['cmid' => $cmid, 'courseid' => $courseid]) ?: null;
    }

    /**
     * Plain text as the HTML that shows exactly that text, so filters such as MathJax still apply.
     *
     * @param string $text Plain text.
     * @return string HTML.
     */
    private static function html(string $text): string {
        $escaped = htmlspecialchars(str_replace(["\r\n", "\r"], "\n", $text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Keeps the indentation of code. Only at the start of a line, so LaTeX is not touched.
        $indented = preg_replace_callback(
            '/^[ \t]+/m',
            static fn(array $match): string => str_replace([' ', "\t"], ['&nbsp;', str_repeat('&nbsp;', 4)], $match[0]),
            $escaped
        );
        return str_replace("\n", '<br />', $indented);
    }

    /**
     * Creates the empty quiz. What the teacher does not choose comes from the site's quiz settings.
     *
     * @param \stdClass $course Course record.
     * @param array     $data   Output of validate().
     * @return int Course module id.
     */
    private static function create_quiz(\stdClass $course, array $data): int {
        global $DB;

        $config = get_config('quiz');
        $info = (object) [
            // Activity.
            // Marks a new activity: core then gives its grade item the default weight of the category.
            'add'                        => 'quiz',
            'modulename'                 => 'quiz',
            'module'                     => $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST),
            'course'                     => $course->id,
            'section'                    => $data['section'],
            'name'                       => $data['name'],
            'intro'                      => self::html(trim($data['intro'])),
            'introformat'                => FORMAT_HTML,
            'showdescription'            => 0,
            'visible'                    => $data['visible'] ? 1 : 0,
            'visibleoncoursepage'        => 1,
            'cmidnumber'                 => '',
            'groupmode'                  => (int) $course->groupmode,
            'groupingid'                 => (int) $course->defaultgroupingid,
            'availability'               => null,
            'completion'                 => 0,
            'completionview'             => 0,
            'completionexpected'         => 0,
            'completionpassgrade'        => 0,
            'completiongradeitemnumber'  => null,
            // Chosen by the teacher.
            'timeopen'                   => $data['timeopen'],
            'timeclose'                  => $data['timeclose'],
            'timelimit'                  => $data['timelimit'],
            'grade'                      => $data['grade'],
            'gradepass'                  => $data['gradepass'],
            'attempts'                   => $data['attempts'],
            'shuffleanswers'             => $data['shuffleanswers'] ? 1 : 0,
            'quizpassword'               => $data['password'],
            // Site defaults.
            'sumgrades'                  => 0,
            'overduehandling'            => $config->overduehandling ?? 'autosubmit',
            'graceperiod'                => (int) ($config->graceperiod ?? DAYSECS),
            'preferredbehaviour'         => $config->preferredbehaviour ?? 'deferredfeedback',
            'canredoquestions'           => (int) ($config->canredoquestions ?? 0),
            'attemptonlast'              => (int) ($config->attemptonlast ?? 0),
            'grademethod'                => (int) ($config->grademethod ?? QUIZ_GRADEHIGHEST),
            'decimalpoints'              => (int) ($config->decimalpoints ?? 2),
            'questiondecimalpoints'      => (int) ($config->questiondecimalpoints ?? -1),
            'questionsperpage'           => (int) ($config->questionsperpage ?? 1),
            'navmethod'                  => $config->navmethod ?? QUIZ_NAVMETHOD_FREE,
            'subnet'                     => $config->subnet ?? '',
            'browsersecurity'            => $config->browsersecurity ?? '-',
            'delay1'                     => (int) ($config->delay1 ?? 0),
            'delay2'                     => (int) ($config->delay2 ?? 0),
            'showuserpicture'            => (int) ($config->showuserpicture ?? 0),
            'showblocks'                 => (int) ($config->showblocks ?? 0),
            'allowofflineattempts'       => 0,
            'completionattemptsexhausted' => 0,
            'completionminattempts'      => 0,
            // Only used from Moodle 5.3 on; ignored before.
            'duedate'                    => 0,
            'precreateattempts'          => null,
        ];

        // What students can review, in the shape the settings form sends it.
        $moments = [
            'during' => false,
            'immediately' => $data['reviewmode'] === 'immediately',
            'open' => $data['reviewmode'] === 'immediately',
            'closed' => $data['reviewmode'] !== 'never',
        ];
        $fields = ['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback',
            'rightanswer', 'overallfeedback'];
        foreach ($moments as $moment => $allowed) {
            foreach ($fields as $field) {
                $info->{$field . $moment} = (int) $allowed;
            }
        }

        // The mark each question is worth gives no answer away, so it always shows during the attempt.
        $info->maxmarksduring = 1;

        return (int) add_moduleinfo($info, $course)->coursemodule;
    }

    /**
     * Creates the questions in the quiz's own bank and puts them in the quiz, in order.
     *
     * @param \stdClass $course Course record.
     * @param int       $cmid   Course module id of the quiz.
     * @param array     $data   Output of validate().
     */
    private static function add_questions(\stdClass $course, int $cmid, array $data): void {
        global $CFG, $DB;

        $context = \context_module::instance($cmid);
        // Moodle 5.0 replaced the function that creates the default category.
        $category = (int) $CFG->branch < 500
            ? question_make_default_categories([$context])
            : question_get_default_category($context->id, true);

        $instance = $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $instance], '*', MUST_EXIST);
        $quiz->cmid = $cmid;

        foreach ($data['questions'] as $question) {
            $saved = self::save_question($question, $category, $data['shuffleanswers']);
            quiz_add_quiz_question($saved, $quiz, 0, $question['maxmark']);
        }
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    }

    /**
     * Saves one question, filling in what its editing form would send.
     *
     * @param array     $question       Normalised question.
     * @param \stdClass $category       Question category.
     * @param bool      $shuffleanswers Whether options are shuffled.
     * @return int Question id.
     */
    private static function save_question(array $question, \stdClass $category, bool $shuffleanswers): int {
        $qtypes = ['multiple_choice' => 'multichoice', 'true_false' => 'truefalse', 'open' => 'essay'];
        $qtype = $qtypes[$question['question_type']];
        $text = static fn(string $plain): array => ['text' => self::html($plain), 'format' => FORMAT_HTML];

        // Question names are for teachers only; angle brackets would be stripped as tags.
        $name = str_replace(['<', '>'], ['‹', '›'], preg_replace('/\s+/u', ' ', $question['question']));
        $form = (object) [
            'category' => $category->id . ',' . $category->contextid,
            'name' => \core_text::substr($name, 0, 80),
            'questiontext' => $text($question['question']),
            // The model answer of an essay is for the marker only.
            'generalfeedback' => $text($qtype === 'essay' ? '' : $question['explanation']),
            'defaultmark' => $question['maxmark'],
        ];

        if ($qtype === 'multichoice') {
            $form->penalty = 0.3333333;
            $form->single = 1;
            $form->shuffleanswers = (int) $shuffleanswers;
            $form->answernumbering = 'abc';
            $form->showstandardinstruction = 0;
            $form->answer = array_map($text, $question['options']);
            $form->fraction = [];
            $form->feedback = [];
            foreach (array_keys($question['options']) as $index) {
                $form->fraction[$index] = $index === $question['correct_index'] ? 1.0 : 0.0;
                $form->feedback[$index] = $text('');
            }
            $form->correctfeedback = $text('');
            $form->partiallycorrectfeedback = $text('');
            $form->incorrectfeedback = $text('');
            $form->shownumcorrect = 0;
        } else if ($qtype === 'truefalse') {
            $form->penalty = 1;
            $form->correctanswer = $question['correct_index'] === 0 ? 1 : 0;
            $form->feedbacktrue = $text('');
            $form->feedbackfalse = $text('');
            $form->showstandardinstruction = 0;
        } else {
            $form->penalty = 0;
            $form->responseformat = 'editor';
            $form->responserequired = 1;
            $form->responsefieldlines = 10;
            $form->attachments = 0;
            $form->attachmentsrequired = 0;
            $form->graderinfo = $text($question['explanation']);
            $form->responsetemplate = $text('');
        }

        $record = (object) ['qtype' => $qtype];
        return (int) \question_bank::get_qtype($qtype)->save_question($record, $form)->id;
    }
}
