<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * Lecture d'un dépôt par l'API GitHub, en une fois : historique, tickets,
 * relectures, intégration continue et archive du code au dernier commit.
 *
 * Rien n'est cloné ni exécuté. Le jeton, s'il y en a un, n'est envoyé qu'à
 * api.github.com.
 */
class github {

    const API = 'https://api.github.com';

    /** Commits lus au plus. */
    const MAX_COMMITS = 500;
    /** Commits dont on lit aussi les fichiers modifiés, avec et sans jeton (60 requêtes par heure). */
    const MAX_DETAILS = 100;
    const MAX_DETAILS_ANONYMOUS = 10;
    /** Pull requests dont on lit les relectures. */
    const MAX_REVIEWS = 30;
    const MAX_REVIEWS_ANONYMOUS = 5;
    /** Archive du code (octets). */
    const MAX_ARCHIVE = 104857600;
    /** Extrait conservé des modifications d'un fichier, dans un commit, et de tous les commits réunis (octets). */
    const MAX_PATCH   = 4000;
    const MAX_PATCHES = 5242880;
    /** Lien : longueur du nom de branche, et noms essayés (une requête chacun). */
    const MAX_BRANCH   = 200;
    const MAX_BRANCHES = 5;
    const MAX_REDIRECTS = 3;

    /** Premiers segments d'adresse qui ne sont pas des comptes. */
    const RESERVED = array('about', 'apps', 'codespaces', 'collections', 'contact', 'customer-stories', 'enterprise', 'events',
        'explore', 'features', 'issues', 'join', 'login', 'marketplace', 'new', 'notifications', 'organizations', 'orgs', 'pricing',
        'pulls', 'readme', 'resources', 'search', 'security', 'sessions', 'settings', 'signup', 'site', 'solutions', 'sponsors',
        'stars', 'team', 'topics', 'trending', 'user-attachments', 'users');

    /** @var string */
    private $owner;
    /** @var string */
    private $repo;
    /** @var string branche demandée dans le lien, '' = branche par défaut */
    private $branch;
    /** @var string */
    private $token;

    public function __construct(string $owner, string $repo, string $branch = '', string $token = '') {
        $this->owner  = $owner;
        $this->repo   = $repo;
        $this->branch = $branch;
        $this->token  = $token;
    }

    /**
     * Dépôts GitHub cités dans un texte (HTML accepté), sans doublon.
     *
     * @param string $text
     * @return array[] {owner, repo, branch}
     */
    public static function find_links(string $text): array {
        $text  = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $found = array();
        preg_match_all('~(?<![\w.-])(?:www\.)?github\.com[/:]([A-Za-z0-9][A-Za-z0-9-]{0,38})/([A-Za-z0-9._-]{1,100})'
            . '(?:/tree/([^\s"\'<>?#)\]]+))?~i', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $repo = rtrim(preg_replace('/\.git$/i', '', rtrim($m[2], '.')), '.');
            if ($repo === '' || in_array(strtolower($m[1]), self::RESERVED, true)) {
                continue;
            }
            $key    = strtolower($m[1] . '/' . $repo);
            $branch = isset($m[3]) ? \core_text::substr(rawurldecode(rtrim($m[3], '/.,;')), 0, self::MAX_BRANCH) : '';
            // Le même dépôt cité deux fois : le lien qui précise la branche l'emporte.
            if (!isset($found[$key]) || ($found[$key]['branch'] === '' && $branch !== '')) {
                $found[$key] = array('owner' => $m[1], 'repo' => $repo, 'branch' => $branch);
            }
        }
        return array_values($found);
    }

    /** Jeton configuré, en clair ('' si aucun). */
    public static function configured_token(): string {
        return trim((string)\local_aifeedback\secret::decrypt((string)get_config('local_projectreview', 'githubtoken')));
    }

    public function name(): string {
        return $this->owner . '/' . $this->repo;
    }

    /**
     * Lit le dépôt et télécharge son code.
     *
     * @param string $zippath fichier où écrire l'archive du code
     * @return array voir normalize() ; les noms sont encore ceux de GitHub
     * @throws github_exception
     */
    public function collect(string $zippath): array {
        $base = '/repos/' . rawurlencode($this->owner) . '/' . rawurlencode($this->repo);
        $info = $this->get($base);
        // Dépôt ou compte renommé : le nom actuel évite une redirection à chaque requête.
        if (preg_match('~^([A-Za-z0-9-]+)/([A-Za-z0-9._-]+)$~', (string)($info['full_name'] ?? ''), $m)) {
            list(, $this->owner, $this->repo) = $m;
            $base = '/repos/' . rawurlencode($this->owner) . '/' . rawurlencode($this->repo);
        }
        list($branch, $commits) = $this->commits($base, (string)($info['default_branch'] ?? ''));

        $data = array(
            'url'      => 'https://github.com/' . $this->name(),
            'branch'   => $branch,
            'sha'      => (string)$commits[0]['sha'],
            'created'  => (string)($info['created_at'] ?? ''),
            'fork'     => !empty($info['fork']),
            'private'  => !empty($info['private']),
            'commits'  => $commits,
            'branches' => $this->optional($base . '/branches', array('per_page' => 100)),
            'issues'   => $this->optional($base . '/issues', array('state' => 'all', 'per_page' => 100)),
            'pulls'    => $this->optional($base . '/pulls', array('state' => 'all', 'per_page' => 100)),
            'comments' => $this->optional($base . '/issues/comments', array('per_page' => 100)),
            'reviewcomments' => $this->optional($base . '/pulls/comments', array('per_page' => 100)),
            'milestones'     => $this->optional($base . '/milestones', array('state' => 'all', 'per_page' => 100)),
            'activity' => $this->optional($base . '/activity', array('per_page' => 100)),
        );
        $runs = $this->optional($base . '/actions/runs', array('per_page' => 20));
        $data['runs'] = isset($runs['workflow_runs']) && is_array($runs['workflow_runs']) ? $runs['workflow_runs'] : array();

        $reviews = ($this->token !== '') ? self::MAX_REVIEWS : self::MAX_REVIEWS_ANONYMOUS;
        foreach (array_slice($data['pulls'], 0, $reviews) as $pull) {
            $data['reviews'][(int)$pull['number']] = $this->optional($base . '/pulls/' . (int)$pull['number'] . '/reviews');
        }
        $data['details'] = array();
        $budget = self::MAX_PATCHES;
        foreach (self::sample($commits, ($this->token !== '') ? self::MAX_DETAILS : self::MAX_DETAILS_ANONYMOUS) as $commit) {
            $detail = $this->optional($base . '/commits/' . $commit['sha']);
            if (isset($detail['files'])) {
                $data['details'][$commit['sha']] = self::reduce($detail, $budget);
            }
        }
        $this->download($base . '/zipball/' . $data['sha'], $zippath);
        return self::normalize($data);
    }

    /**
     * Historique de la branche demandée, ou de la branche par défaut.
     *
     * @return array [branche, commits du plus récent au plus ancien]
     */
    private function commits(string $base, string $default): array {
        // « /tree/feature/menu/src » : la branche peut contenir des « / », et être suivie d'un dossier. Git interdit
        // « feature » à côté de « feature/menu » : le plus court nom trouvé est le bon.
        $candidates = array();
        $parts = array_values(array_filter(explode('/', $this->branch), 'strlen'));
        for ($i = 1; $i <= min(count($parts), self::MAX_BRANCHES); $i++) {
            $candidates[] = implode('/', array_slice($parts, 0, $i));
        }
        $candidates[] = $default;
        foreach ($candidates as $i => $branch) {
            try {
                $commits = array();
                for ($page = 1; count($commits) < self::MAX_COMMITS; $page++) {
                    $batch   = $this->get($base . '/commits', array('sha' => $branch, 'per_page' => 100, 'page' => $page));
                    $commits = array_merge($commits, $batch);
                    if (count($batch) < 100) {
                        break;
                    }
                }
                if (!$commits) {
                    throw new github_exception('empty', $this->name());
                }
                return array($branch, $commits);
            } catch (github_exception $e) {
                if ($e->kind !== 'notfound' || $i === count($candidates) - 1) {
                    throw $e;
                }
            }
        }
        throw new github_exception('empty', $this->name());
    }

    /**
     * Détail d'un commit, réduit à ce que lit normalize(). Au-delà du volume
     * total, seuls les noms des fichiers et le nombre de lignes sont gardés.
     *
     * @param array $detail réponse de l'API
     * @param int   $budget octets d'extraits encore disponibles
     */
    private static function reduce(array $detail, int &$budget): array {
        $files = array();
        foreach (array_filter((array)$detail['files'], 'is_array') as $file) {
            $patch = \core_text::substr((string)($file['patch'] ?? ''), 0, self::MAX_PATCH);
            $patch = (strlen($patch) <= $budget) ? $patch : '';
            $budget -= strlen($patch);
            $files[] = array('patch' => $patch) + array_intersect_key($file,
                array_flip(array('filename', 'status', 'additions', 'deletions')));
        }
        return array('stats' => $detail['stats'] ?? array(), 'files' => $files);
    }

    /**
     * Échantillon régulier, du premier au dernier commit.
     *
     * @param array $items
     * @param int   $max
     * @return array
     */
    public static function sample(array $items, int $max): array {
        $count = count($items);
        if ($count <= $max) {
            return $items;
        }
        $out = array();
        for ($i = 0; $i < $max; $i++) {
            $index = (int)round($i * ($count - 1) / ($max - 1));
            $out[$index] = $items[$index];
        }
        return array_values($out);
    }

    // =====================================================================
    //  MISE EN FORME
    // =====================================================================

    /**
     * Réponses de l'API réduites à ce qui sert, auteurs remplacés par A, B, C…
     *
     * @param array $data réponses brutes
     * @return array {repo, people, commits, branches, tickets, milestones, runs, forced, clock}
     */
    public static function normalize(array $data): array {
        $people  = new people();
        $commits = array();
        foreach ($data['commits'] as $c) {
            $author = $c['commit']['author'] ?? array();
            $key    = $people->add((string)($author['name'] ?? ''), (string)($author['email'] ?? ''),
                (string)($c['author']['login'] ?? ''));
            $commit = array(
                'sha'     => (string)$c['sha'],
                'date'    => (int)strtotime((string)($author['date'] ?? '')),
                'author'  => $key,
                'message' => trim((string)($c['commit']['message'] ?? '')),
                'merge'   => count((array)($c['parents'] ?? array())) > 1,
                'files'   => null,
            );
            if (isset($data['details'][$c['sha']])) {
                $detail = $data['details'][$c['sha']];
                $commit['add']   = (int)($detail['stats']['additions'] ?? 0);
                $commit['del']   = (int)($detail['stats']['deletions'] ?? 0);
                $commit['files'] = array();
                foreach ((array)$detail['files'] as $f) {
                    $commit['files'][] = array(
                        'path'   => (string)($f['filename'] ?? ''),
                        'status' => (string)($f['status'] ?? ''),
                        'add'    => (int)($f['additions'] ?? 0),
                        'del'    => (int)($f['deletions'] ?? 0),
                        'patch'  => (string)($f['patch'] ?? ''),
                    );
                }
            }
            $commits[] = $commit;
        }

        $pulls = array();
        foreach ($data['pulls'] as $p) {
            $pulls[(int)$p['number']] = $p;
        }
        $tickets = array();
        foreach ($data['issues'] as $i) {
            $number = (int)($i['number'] ?? 0);
            $pull   = isset($i['pull_request']) ? ($pulls[$number] ?? array()) : null;
            $ticket = array(
                'number'    => $number,
                'pull'      => $pull !== null,
                'title'     => (string)($i['title'] ?? ''),
                'body'      => self::readable($i['body'] ?? ''),
                'state'     => (string)($i['state'] ?? ''),
                'author'    => $people->login((string)($i['user']['login'] ?? '')),
                'created'   => (int)strtotime((string)($i['created_at'] ?? '')),
                'closed'    => empty($i['closed_at']) ? 0 : (int)strtotime((string)$i['closed_at']),
                'labels'    => array_values(array_filter(array_column((array)($i['labels'] ?? array()), 'name'))),
                'milestone' => (string)($i['milestone']['title'] ?? ''),
                'assignees' => array(),
                'comments'  => array(),
            );
            foreach ((array)($i['assignees'] ?? array()) as $user) {
                $ticket['assignees'][] = $people->login((string)($user['login'] ?? ''));
            }
            if ($pull !== null) {
                $ticket['merged'] = empty($pull['merged_at']) ? 0 : (int)strtotime((string)$pull['merged_at']);
                // null : relectures non lues (limite de requêtes).
                $ticket['reviews'] = isset($data['reviews'][$number]) ? array() : null;
                foreach ((array)($data['reviews'][$number] ?? array()) as $review) {
                    $reviewer = $people->login((string)($review['user']['login'] ?? ''));
                    if ($reviewer !== $ticket['author']) { // Une réponse de l'auteur n'est pas une relecture.
                        $ticket['reviews'][] = array('author' => $reviewer, 'state' => (string)($review['state'] ?? ''),
                            'body' => self::readable($review['body'] ?? ''));
                    }
                }
            }
            $tickets[$number] = $ticket;
        }
        foreach (array('comments' => 'issue_url', 'reviewcomments' => 'pull_request_url') as $source => $field) {
            foreach ($data[$source] as $comment) {
                $number = (int)substr((string)strrchr((string)($comment[$field] ?? ''), '/'), 1);
                if (isset($tickets[$number])) {
                    $tickets[$number]['comments'][] = array(
                        'author' => $people->login((string)($comment['user']['login'] ?? '')),
                        'body'   => self::readable($comment['body'] ?? ''),
                        'path'   => (string)($comment['path'] ?? ''),
                    );
                }
            }
        }
        ksort($tickets);

        $forced = 0;
        foreach ($data['activity'] as $event) {
            $forced += (($event['activity_type'] ?? '') === 'force_push') ? 1 : 0;
        }
        $runs = array();
        foreach ($data['runs'] as $run) {
            $runs[] = array('name' => (string)($run['name'] ?? ''), 'result' => (string)($run['conclusion'] ?? $run['status'] ?? ''),
                'date' => (int)strtotime((string)($run['created_at'] ?? '')));
        }

        // Les noms disparaissent aussi des messages, avant tout envoi au modèle.
        $people->finish($commits);
        foreach ($commits as &$commit) {
            $commit['author']  = $people->letter($commit['author']);
            $commit['message'] = $people->mask($commit['message']);
        }
        unset($commit);
        list($commits, $clock) = clock::fix($commits, $data['commits'], $data['activity']);
        foreach ($tickets as &$ticket) {
            $ticket['author']    = $people->letter($ticket['author']);
            $ticket['assignees'] = array_map(array($people, 'letter'), $ticket['assignees']);
            $ticket['title']     = $people->mask($ticket['title']);
            $ticket['body']      = $people->mask($ticket['body']);
            foreach (array('comments', 'reviews') as $list) {
                foreach ((array)($ticket[$list] ?? array()) as $i => $entry) {
                    $ticket[$list][$i]['author'] = $people->letter($entry['author']);
                    $ticket[$list][$i]['body']   = $people->mask($entry['body']);
                }
            }
        }
        unset($ticket);

        return array(
            'repo'       => array_intersect_key($data, array_flip(array('url', 'branch', 'sha', 'created', 'fork', 'private'))),
            'people'     => $people->export(),
            'commits'    => $commits,
            'branches'   => array_values(array_filter(array_column($data['branches'], 'name'))),
            'tickets'    => array_values($tickets),
            'milestones' => array_values(array_filter(array_column($data['milestones'], 'title'))),
            'runs'       => $runs,
            'forced'     => $forced,
            'clock'      => $clock,
        );
    }

    /** Texte d'un ticket : la suite ne serait jamais montrée à l'agent. */
    private static function readable($text): string {
        return \core_text::substr((string)$text, 0, workspace::MAX_CHARS);
    }

    // =====================================================================
    //  REQUÊTES
    // =====================================================================

    /** Donnée facultative : vide si le dépôt ne l'offre pas (tickets désactivés…). */
    private function optional(string $path, array $params = array()): array {
        try {
            return $this->get($path, $params);
        } catch (github_exception $e) {
            if (in_array($e->kind, array('notfound', 'unauthorized', 'empty'), true)) {
                return array();
            }
            throw $e;
        }
    }

    private function get(string $path, array $params = array()): array {
        $url = self::API . $path . ($params ? '?' . http_build_query($params, '', '&') : '');
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            list($code, $headers, $body) = $this->http($url);
            $location = (string)($headers['location'] ?? '');
            // Dépôt renommé. Le jeton part avec chaque requête : jamais vers un autre hôte.
            if ($code < 300 || $code >= 400 || strpos($location, self::API . '/') !== 0) {
                break;
            }
            $url = $location;
        }
        $this->check($code, $headers, $body);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new github_exception('unavailable', $this->name(), 0, 'réponse illisible de ' . $path);
        }
        return $data;
    }

    private function check(int $code, array $headers, string $body) {
        if ($code >= 200 && $code < 300) {
            return;
        }
        $debug = 'HTTP ' . $code . ' ' . substr($body, 0, 300);
        if ($code === 429 || ($code === 403 && (($headers['x-ratelimit-remaining'] ?? '') === '0'
                || isset($headers['retry-after']) || stripos($body, 'rate limit') !== false))) {
            $retry = isset($headers['retry-after']) ? time() + (int)$headers['retry-after']
                : (int)($headers['x-ratelimit-reset'] ?? 0);
            throw new github_exception('ratelimit', $this->name(), max($retry, time() + 60), $debug);
        }
        if ($code === 409) {
            throw new github_exception('empty', $this->name(), 0, $debug);
        }
        if ($code === 401) {
            throw new github_exception('badtoken', $this->name(), 0, $debug);
        }
        if (in_array($code, array(403, 451), true)) {
            throw new github_exception('unauthorized', $this->name(), 0, $debug);
        }
        if (in_array($code, array(404, 410, 422), true)) {
            throw new github_exception('notfound', $this->name(), 0, $debug);
        }
        throw new github_exception('unavailable', $this->name(), 0, $debug);
    }

    /** L'archive est servie par un autre hôte : la redirection est suivie sans le jeton. */
    private function download(string $path, string $zippath) {
        list($code, $headers, $body) = $this->http(self::API . $path);
        $location = (string)($headers['location'] ?? '');
        if ($code < 300 || $code >= 400) {
            $this->check($code, $headers, $body);
        }
        if (!preg_match('~^https://codeload\.github\.com/~', $location)) {
            throw new github_exception('unavailable', $this->name(), 0, 'redirection inattendue de l\'archive');
        }
        list($code, $headers, $body) = $this->http($location, $zippath);
        if (is_file($zippath) && filesize($zippath) > self::MAX_ARCHIVE) {
            throw new github_exception('toobig', $this->name());
        }
        $this->check($code, $headers, $body);
    }

    /**
     * Une requête GET, sans suivre les redirections.
     *
     * @param string      $url
     * @param string|null $tofile fichier où écrire la réponse
     * @return array [code HTTP, en-têtes en minuscules, corps]
     * @throws github_exception GitHub injoignable
     */
    protected function http(string $url, ?string $tofile = null): array {
        $curl   = new \curl();
        $header = array('Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28');
        if ($this->token !== '' && strpos($url, self::API . '/') === 0) {
            $header[] = 'Authorization: Bearer ' . $this->token;
        }
        $curl->setHeader($header);
        $options = array('CURLOPT_USERAGENT' => 'Moodle-local_projectreview', 'CURLOPT_FOLLOWLOCATION' => 0,
            'CURLOPT_CONNECTTIMEOUT' => 10, 'CURLOPT_TIMEOUT' => ($tofile === null) ? 30 : 180);
        if ($tofile === null) {
            $body = (string)$curl->get($url, array(), $options);
        } else {
            $options['CURLOPT_NOPROGRESS'] = false;
            $options['CURLOPT_PROGRESSFUNCTION'] = function($handle, $total, $done) {
                return ($done > self::MAX_ARCHIVE) ? 1 : 0;
            };
            $curl->download_one($url, null, $options + array('filepath' => $tofile));
            $body = '';
        }
        $info = is_array($curl->info) ? $curl->info : array();
        if ($curl->get_errno()) {
            if ($tofile !== null && (int)$curl->get_errno() === CURLE_ABORTED_BY_CALLBACK) {
                throw new github_exception('toobig', $this->name());
            }
            throw new github_exception('unavailable', $this->name(), 0, 'curl ' . $curl->get_errno() . ' ' . $curl->error);
        }
        $headers = array();
        foreach ((array)$curl->getResponse() as $name => $value) {
            $headers[strtolower((string)$name)] = is_array($value) ? (string)end($value) : trim((string)$value);
        }
        return array((int)($info['http_code'] ?? 0), $headers, $body);
    }
}
