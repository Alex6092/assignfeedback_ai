<?php
namespace local_aibridge\writer;

defined('MOODLE_INTERNAL') || die();

use core_courseformat\formatactions;

/**
 * Suppression des brouillons du pont. Seul ce que le pont a créé (registre
 * local_aibridge_created) peut être supprimé, et seulement tant que c'est
 * masqué et sans travail d'élève : dès qu'un enseignant publie un objet, le
 * pont n'y touche plus, même remasqué ensuite s'il a servi.
 * Une catégorie de questions n'a pas de visibilité : elle n'est supprimée que
 * si toutes ses questions viennent du compte du pont et ne servent plus. Il en
 * va de même des questions rangées dans une activité (banque, test), qui
 * partent avec elle.
 */
class draft_writer {

    const TYPES = array(created::CM, created::SECTION, created::COURSE, question_writer::CATEGORY);

    /**
     * Supprime un brouillon.
     *
     * @param string $type   cm, section (id de course_sections), course ou questioncategory
     * @param int    $id
     * @param bool   $dryrun vérifier sans supprimer
     * @return array
     */
    public static function delete(string $type, int $id, bool $dryrun): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        if (!in_array($type, self::TYPES, true)) {
            throw new \moodle_exception('error_drafttype', 'local_aibridge', '', $type);
        }
        if (!created::has($type, $id)) {
            throw new \moodle_exception('error_notcreated', 'local_aibridge', '', $type . ' ' . $id);
        }

        switch ($type) {
            case created::CM:
                $cm = $DB->get_record('course_modules', array('id' => $id, 'deletioninprogress' => 0));
                if (!$cm) {
                    created::remove($type, $id);
                    throw new \moodle_exception('error_draftgone', 'local_aibridge', '', $type . ' ' . $id);
                }
                guard::require_course((int)$cm->course);
                if ((int)$cm->visible !== 0) {
                    throw new \moodle_exception('error_draftvisible', 'local_aibridge', '', $type . ' ' . $id);
                }
                guard::require_no_student_work($cm);
                self::require_own_questions($id, \context_module::instance($id));
                if (!$dryrun) {
                    formatactions::cm((int)$cm->course)->delete($id);
                    created::remove($type, $id);
                }
                return array('deleted' => !$dryrun, 'type' => $type, 'id' => $id, 'courseid' => (int)$cm->course);

            case created::SECTION:
                $section = $DB->get_record('course_sections', array('id' => $id));
                if (!$section) {
                    created::remove($type, $id);
                    throw new \moodle_exception('error_draftgone', 'local_aibridge', '', $type . ' ' . $id);
                }
                $course = guard::require_course((int)$section->course);
                if ((int)$section->section === 0) {
                    throw new \moodle_exception('error_sectionzero', 'local_aibridge');
                }
                if ((int)$section->visible !== 0) {
                    throw new \moodle_exception('error_draftvisible', 'local_aibridge', '', $type . ' ' . $id);
                }
                if (trim((string)$section->sequence) !== '') {
                    throw new \moodle_exception('error_sectionnotempty', 'local_aibridge', '', $section->section);
                }
                if (!$dryrun) {
                    $info = get_fast_modinfo($course)->get_section_info_by_id($id);
                    formatactions::section($course)->delete($info, false);
                    created::remove($type, $id);
                }
                return array('deleted' => !$dryrun, 'type' => $type, 'id' => $id, 'courseid' => (int)$course->id,
                    'section' => (int)$section->section);

            case created::COURSE:
                $course = guard::require_course($id);
                require_capability('moodle/course:delete', \context_course::instance($id));
                if ((int)$course->visible !== 0) {
                    throw new \moodle_exception('error_draftvisible', 'local_aibridge', '', $type . ' ' . $id);
                }
                // Un cours n'est un brouillon que si tout ce qu'il contient vient du pont et reste masqué.
                foreach ($DB->get_records('course_modules', array('course' => $id, 'deletioninprogress' => 0),
                        '', 'id, visible, module, instance') as $cm) {
                    if (!created::has(created::CM, (int)$cm->id) || (int)$cm->visible !== 0) {
                        throw new \moodle_exception('error_coursenotdraft', 'local_aibridge', '', $cm->id);
                    }
                    guard::require_no_student_work($cm);
                    self::require_own_questions((int)$cm->id, \context_course::instance($id));
                }
                if (!$dryrun) {
                    delete_course($course, false);
                    created::remove_course($id);
                }
                return array('deleted' => !$dryrun, 'type' => $type, 'id' => $id, 'courseid' => $id);

            case question_writer::CATEGORY:
                return self::delete_category($id, $dryrun);
        }
        return array();
    }

    /**
     * Supprime une catégorie de questions créée par le pont, ses sous-catégories
     * (« — IA ») et leurs questions, pour réimporter au même nom. Refusé si une
     * sous-catégorie ne vient pas du pont, si une question (ou une de ses
     * versions) a été créée ou modifiée par un autre compte, ou si une question
     * sert encore, tirages aléatoires compris : supprimer d'abord le test qui
     * l'utilise.
     *
     * @return array
     */
    private static function delete_category(int $id, bool $dryrun): array {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/questionlib.php');

        $type = question_writer::CATEGORY;
        $category = $DB->get_record('question_categories', array('id' => $id));
        if (!$category) {
            created::remove($type, $id);
            throw new \moodle_exception('error_draftgone', 'local_aibridge', '', $type . ' ' . $id);
        }
        $coursecontext = \context::instance_by_id((int)$category->contextid)->get_course_context(false);
        if (!$coursecontext) {
            throw new \moodle_exception('error_notcreated', 'local_aibridge', '', $type . ' ' . $id);
        }
        $course = guard::require_course((int)$coursecontext->instanceid);

        $manager = new \core_question\category_manager();
        $ids = self::category_tree($id);
        $questionids = array();
        foreach ($ids as $catid) {
            if (!created::has($type, $catid)) {
                throw new \moodle_exception('error_notcreated', 'local_aibridge', '', $type . ' ' . $catid);
            }
            $questionids = array_merge($questionids, $manager->get_real_question_ids_in_category($catid));
        }
        if ($questionids) {
            list($insql, $params) = $DB->get_in_or_equal($questionids);
            $params[] = (int)$USER->id;
            if ($DB->record_exists_select('question', "id $insql AND createdby <> ?", $params)) {
                throw new \moodle_exception('error_categoryforeign', 'local_aibridge', '', $category->name);
            }
            if (questions_in_use($questionids)) {
                throw new \moodle_exception('error_categoryinuse', 'local_aibridge', '', $category->name);
            }
        }
        if (self::drawn_at_random($ids)) {
            throw new \moodle_exception('error_categoryinuse', 'local_aibridge', '', $category->name);
        }

        // Moodle garde toujours une catégorie par banque : la dernière est vidée, prête pour un nouvel import.
        $kept = $manager->is_only_child_of_top_category_in_context($id);
        if (!$dryrun) {
            foreach ($ids as $catid) {
                foreach ($manager->get_real_question_ids_in_category($catid) as $questionid) {
                    question_delete_question($questionid);
                }
                if ($kept && $catid === $id) {
                    continue;
                }
                $manager->delete_category($catid);
                created::remove($type, $catid);
            }
        }
        return array('deleted' => !$dryrun, 'type' => $type, 'id' => $id, 'courseid' => (int)$course->id,
            'category' => $category->name, 'categories' => count($ids), 'questions' => count($questionids),
            'keptempty' => $kept);
    }

    /**
     * Questions rangées dans une activité (banque de questions, test) : Moodle les
     * supprime avec elle. Refusé si l'une ne vient pas du pont, ou si un test placé
     * hors de ce qu'on supprime s'en sert. Une catégorie étrangère mais vide est
     * admise : Moodle en crée une lui-même à l'ouverture de la banque.
     *
     * @param int      $cmid
     * @param \context $scope ce qui est supprimé : l'activité, ou son cours entier
     */
    private static function require_own_questions(int $cmid, \context $scope): void {
        global $DB, $USER;
        $contextid = (int)\context_module::instance($cmid)->id;
        $entries = '{question_categories} qc
                    JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id';
        $foreign = $DB->record_exists_sql(
            "SELECT 1 FROM $entries
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
               JOIN {question} q ON q.id = qv.questionid
          LEFT JOIN {" . created::TABLE . "} own ON own.objecttype = ? AND own.objectid = qc.id
              WHERE qc.contextid = ? AND (own.id IS NULL OR q.createdby <> ?)",
            array(question_writer::CATEGORY, $contextid, (int)$USER->id));
        if ($foreign) {
            throw new \moodle_exception('error_bankforeign', 'local_aibridge', '', 'cm ' . $cmid);
        }
        $users = $DB->get_fieldset_sql(
            "SELECT DISTINCT qr.usingcontextid FROM $entries
               JOIN {question_references} qr ON qr.questionbankentryid = qbe.id
              WHERE qc.contextid = ?", array($contextid));
        $categories = $DB->get_fieldset_select('question_categories', 'id', 'contextid = ?', array($contextid));
        if (self::used_outside($users, $scope) || self::drawn_at_random($categories, $scope)) {
            throw new \moodle_exception('error_bankinuse', 'local_aibridge', '', 'cm ' . $cmid);
        }
    }

    /**
     * Un tirage aléatoire porte-t-il sur une de ces catégories, directement ou par
     * une catégorie parente dont il prend aussi les sous-catégories ?
     *
     * @param int[]         $categoryids
     * @param \context|null $scope tirages à ignorer : ceux des tests supprimés en même temps
     */
    private static function drawn_at_random(array $categoryids, ?\context $scope = null): bool {
        global $DB;
        $parents = array();
        foreach ($categoryids as $id) {
            while ($id = (int)$DB->get_field('question_categories', 'parent', array('id' => $id))) {
                $parents[$id] = $id;
            }
        }
        $users = array();
        $draws = $DB->get_recordset('question_set_references', null, '', 'id, usingcontextid, filtercondition');
        foreach ($draws as $draw) {
            $filter = json_decode((string)$draw->filtercondition, true);
            $category = $filter['filter']['category'] ?? array();
            // Autres formats : ceux des tirages posés avant Moodle 4.3 et 4.4.
            $drawn = (array)($category['values'] ?? $filter['questioncategoryid'] ?? array());
            $deep = !empty($category['filteroptions']['includesubcategories'])
                || !empty($category['includesubcategories']) || !empty($filter['includingsubcategories']);
            if (array_intersect($drawn, $categoryids) || ($deep && array_intersect($drawn, $parents))) {
                $users[] = (int)$draw->usingcontextid;
            }
        }
        $draws->close();
        return self::used_outside($users, $scope);
    }

    /**
     * L'un de ces contextes existe-t-il encore hors de $scope ?
     *
     * @param int[]         $contextids
     * @param \context|null $scope null : tout contexte existant compte
     */
    private static function used_outside(array $contextids, ?\context $scope): bool {
        foreach (array_unique($contextids) as $contextid) {
            $context = \context::instance_by_id((int)$contextid, IGNORE_MISSING);
            if ($context && (!$scope || !in_array((int)$scope->id, array_map('intval', $context->get_parent_context_ids(true)), true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Une catégorie et toutes ses descendantes, les plus profondes d'abord
     * (ordre de suppression).
     *
     * @return int[]
     */
    private static function category_tree(int $id): array {
        global $DB;
        $out = array();
        foreach ($DB->get_fieldset_select('question_categories', 'id', 'parent = ?', array($id)) as $child) {
            $out = array_merge($out, self::category_tree((int)$child));
        }
        $out[] = $id;
        return $out;
    }
}
