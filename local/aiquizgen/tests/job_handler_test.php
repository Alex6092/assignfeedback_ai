<?php
namespace local_aiquizgen;

/**
 * Machine à états du générateur de tests : enchaînement des étapes et rappel
 * des questions déjà générées.
 *
 * @package    local_aiquizgen
 * @covers     \local_aiquizgen\job_handler
 */
final class job_handler_test extends \advanced_testcase {

    /** Appelle une méthode privée. */
    private function call($object, string $method, array $args) {
        $m = new \ReflectionMethod(job_handler::class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($m->isStatic() ? null : $object, $args);
    }

    public function test_steps_follow_requested_types(): void {
        $counts = array('mcq' => 3, 'shortanswer' => 0, 'essay' => 2, 'answersselect' => 0, 'coderunner' => 0);
        $this->assertSame('mcq', $this->call(null, 'next_step', array($counts, '')));
        $this->assertSame('essay', $this->call(null, 'next_step', array($counts, 'mcq')));
        $this->assertSame(job_handler::STEP_BUILD, $this->call(null, 'next_step', array($counts, 'essay')));
    }

    public function test_previous_questions_are_recalled(): void {
        $handler = new job_handler();
        $this->assertSame('', $this->call($handler, 'previous_block', array(array())));

        $block = $this->call($handler, 'previous_block', array(array(
            'mcq'   => array(array('name' => 'Masque réseau', 'questiontext' => '<p>Quel est le masque de /24 ?</p>')),
            'essay' => array(array('name' => 'Routage', 'questiontext' => str_repeat('a', 500))),
        )));
        $this->assertStringContainsString('QUESTIONS DÉJÀ GÉNÉRÉES', $block);
        $this->assertStringContainsString('Masque réseau — Quel est le masque de /24 ?', $block);
        $this->assertStringContainsString('Ne repose aucune de ces questions', $block);
        // Énoncés longs tronqués.
        $this->assertStringNotContainsString(str_repeat('a', 300), $block);
    }

    public function test_previous_block_is_capped(): void {
        $many = array();
        for ($i = 0; $i < 200; $i++) {
            $many[] = array('name' => 'Q' . $i, 'questiontext' => str_repeat('mot ', 50));
        }
        $block = $this->call(new job_handler(), 'previous_block', array(array('mcq' => $many)));
        $this->assertLessThan(job_handler::PREVIOUS_TOTAL_CHARS + 1000, \core_text::strlen($block));
        $this->assertStringContainsString('- (…)', $block);
    }

    public function test_long_steps_are_split(): void {
        $job = (object)array('id' => 1, 'params' => json_encode(array('mcqcount' => 23)), 'generated' => null);
        $this->assertSame(10, $this->call(null, 'batch_count', array($job, 'mcq')));
        $this->assertSame('{"rowid":1,"step":"mcq"}', json_encode($this->call(null, 'payload', array($job, 'mcq'))));

        $job->generated = json_encode(array('mcq' => array(), job_handler::BATCHES_DONE => array('mcq' => 2)));
        $this->assertSame(3, $this->call(null, 'batch_count', array($job, 'mcq')));
        $this->assertSame(2, $this->call(null, 'payload', array($job, 'mcq'))->batch);

        $job->generated = json_encode(array('mcq' => array(), job_handler::BATCHES_DONE => array('mcq' => 3)));
        $this->assertSame(0, $this->call(null, 'batch_count', array($job, 'mcq')));
    }

    public function test_code_is_kept_in_answers(): void {
        $handler = new job_handler();
        $plain   = function(array $answers) use ($handler) {
            return $this->call($handler, 'plain_answers', array($answers));
        };
        // La mise en forme qui trahirait la bonne réponse est retirée.
        $this->assertSame(array('4', '5'), $plain(array('<strong>4</strong>', '5')));
        // Le code est gardé, y compris quand les balises sont le sujet.
        $this->assertSame(array('#include <iostream>', 'i<n'), $plain(array('#include <iostream>', 'i<n')));
        $this->assertSame(array('<b>', '<i>'), $plain(array('<b>', '<i>')));
        // Réponse vide ou en double : question inutilisable.
        $this->assertNull($plain(array('a', ' ')));
        $this->assertNull($plain(array('a', 'a')));
    }

    public function test_question_text_is_harmless(): void {
        $html = $this->call(new job_handler(), 'ensure_html',
            array('<p onclick="x()">Avec #include &lt;stdio.h&gt; ou <iostream> ?</p><script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringContainsString('&lt;iostream&gt;', $html);
    }
}
