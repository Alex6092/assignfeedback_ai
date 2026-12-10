<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Confrontation déterministe du rapport de TP avec la VM de cours (PHP pur,
 * testable sans Moodle) :
 *
 *  - commandes revendiquées dans le rapport (lignes avec invite
 *    « user@hôte:~$ », « $ », « # », blocs de code, lignes qui commencent par
 *    une commande connue), retrouvées ou non dans la trace de la VM ;
 *  - traces attendues par l'enseignant (vmexpected) ;
 *  - verdict des vérifications d'état (vmchecks) ;
 *  - identité : invites d'une autre machine ou d'un autre compte ;
 *  - profil d'activité (nombre de commandes, première et dernière).
 *
 * Le résultat est stocké avec la preuve (panneau enseignant) et résumé à
 * l'IA par vm_prompt.
 *
 * Compatibilité PHP : 7.2+.
 *
 * @package assignfeedback_ai
 */
class vm_check {

    /** Nombre maximal de commandes revendiquées retenues. */
    const MAX_CLAIMED = 60;

    /** Similarité de jetons à partir de laquelle deux commandes concordent. */
    const SIMILARITY = 0.8;

    /** Correspondances d'une commande revendiquée. */
    const MATCH_EXACT = 'exact';
    const MATCH_SIMILAR = 'similar';
    const MATCH_UNTIMED = 'untimed';
    const MATCH_NONE = 'none';
    const MATCH_UNKNOWN = 'unknown';

    /** Commandes reconnues en début de ligne sans invite (rapports de TP réseau / système). */
    const KNOWN = array(
        'sudo', 'su', 'apt', 'apt-get', 'aptitude', 'dpkg', 'snap', 'systemctl', 'service', 'journalctl',
        'ufw', 'iptables', 'ip6tables', 'iptables-save', 'iptables-restore', 'nft', 'firewall-cmd',
        'ip', 'ifconfig', 'ifup', 'ifdown', 'ss', 'netstat', 'ping', 'traceroute', 'tracepath', 'mtr',
        'nmap', 'curl', 'wget', 'ssh', 'ssh-keygen', 'ssh-copy-id', 'ssh-keyscan', 'scp', 'sftp', 'rsync',
        'fail2ban-client', 'sshd', 'useradd', 'adduser', 'usermod', 'userdel', 'deluser', 'passwd', 'chpasswd',
        'chage', 'groupadd', 'addgroup', 'gpasswd', 'chmod', 'chown', 'chgrp', 'chattr', 'lsattr', 'setfacl',
        'getfacl', 'mkdir', 'rmdir', 'touch', 'cp', 'mv', 'rm', 'ln', 'cat', 'tail', 'head', 'grep', 'egrep',
        'find', 'locate', 'nano', 'vim', 'vi', 'sed', 'awk', 'echo', 'printf', 'tee', 'ls', 'cd', 'mount',
        'umount', 'openssl', 'certbot', 'a2enmod', 'a2dismod', 'a2ensite', 'a2dissite', 'a2enconf',
        'apache2ctl', 'apachectl', 'nginx', 'mysql', 'mariadb', 'mysqladmin', 'mysqldump', 'psql',
        'docker', 'docker-compose', 'podman', 'git', 'python3', 'python', 'pip', 'pip3', 'crontab',
        'sysctl', 'hostnamectl', 'timedatectl', 'visudo', 'whoami', 'lsof', 'ps', 'kill', 'pkill',
        'killall', 'df', 'du', 'uname', 'hostname', 'nslookup', 'dig', 'resolvectl', 'dhclient', 'netplan',
        'nmcli', 'wg', 'wg-quick', 'openvpn', 'tcpdump', 'tshark', 'auditctl', 'ausearch', 'aureport',
        'lynis', 'rkhunter', 'chkrootkit', 'clamscan', 'freshclam', 'aa-status', 'aa-enforce',
        'apparmor_status', 'getenforce', 'setenforce', 'semanage', 'restorecon', 'modprobe', 'lsmod',
        'reboot', 'shutdown', 'poweroff', 'tar', 'unzip', 'zip', 'gzip', 'stat', 'diff', 'xargs', 'bash',
        'sh', 'logger', 'faillock', 'update-alternatives', 'update-rc.d', 'ldapsearch', 'ldapadd',
        'smbclient', 'smbpasswd', 'testparm', 'named-checkconf', 'named-checkzone', 'rndc', 'bind9',
        'dnsmasq', 'squid', 'htpasswd', 'mkpasswd', 'gpg', 'sha256sum', 'md5sum', 'base64', 'nc', 'ncat',
        'socat', 'telnet', 'arp', 'route', 'brctl', 'bridge', 'ethtool', 'iw', 'dmesg', 'lsblk', 'blkid',
        'fdisk', 'parted', 'mkfs', 'mkswap', 'swapon', 'free', 'top', 'htop', 'uptime', 'last', 'lastb',
        'who', 'id', 'groups', 'env', 'export', 'source', 'history', 'make', 'gcc', 'which', 'whereis',
        'file', 'wc', 'sort', 'uniq', 'cut', 'tr', 'less', 'more', 'watch', 'strace',
    );

    /** Mots qui trahissent une phrase plutôt qu'une commande (ligne sans invite). */
    const STOPWORDS = array(
        'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'est', 'sont', 'pour', 'permet', 'permettent',
        'qui', 'que', 'dans', 'avec', 'sur', 'par', 'ce', 'cette', 'ces', 'on', 'nous', 'vous', 'il',
        'elle', 'ils', 'puis', 'ensuite', 'afin', 'car', 'mais', 'ou', 'et', 'au', 'aux', 'son', 'sa',
        'ses', 'leur', 'pas', 'ne', 'the', 'is', 'are', 'to', 'of', 'and', 'with', 'for', 'this', 'that',
        'then', 'which', 'allows', 'commande', 'fichier', 'fichiers',
    );

    /**
     * Analyse complète.
     *
     * @param string $reporttext texte du rapport (OCR compris)
     * @param array  $evidence   preuve figée : ['status', 'trace' => résultat de local_proxmoxvm]
     * @param array  $checks     vérifications lues par vm_checks::parse()
     * @param array  $expected   traces attendues lues par vm_checks::parse_expected()
     * @param string $script     script d'analyse du devoir ('' : aucun)
     * @return array
     */
    public static function analyse($reporttext, array $evidence, array $checks, array $expected, $script = '') {
        $status = isset($evidence['status']) ? (string)$evidence['status'] : 'error';
        $trace = (isset($evidence['trace']) && is_array($evidence['trace'])) ? $evidence['trace'] : array();
        $ok = ($status === 'ok');

        $claims = self::extract_claims((string)$reporttext);
        $commands = $ok ? self::trace_commands($trace) : array();
        $index = self::index($commands);

        $claimed = array();
        $found = 0;
        foreach ($claims as $claim) {
            $match = $ok ? self::match($claim['norm'], $index) : array('match' => self::MATCH_UNKNOWN, 't' => 0);
            if ($match['match'] !== self::MATCH_NONE && $match['match'] !== self::MATCH_UNKNOWN) {
                $found++;
            }
            $claimed[] = array(
                'cmd' => vm_checks::clip($claim['cmd'], 200),
                'user' => $claim['user'],
                'host' => $claim['host'],
                'match' => $match['match'],
                't' => $match['t'],
            );
        }

        $expect = array();
        foreach ($expected as $item) {
            $hit = $ok ? self::find_expected($item, $commands) : null;
            $expect[] = array(
                'type' => $item['type'],
                'value' => $item['value'],
                'found' => $hit !== null,
                't' => $hit !== null ? $hit : 0,
            );
        }

        $results = (isset($trace['checks']) && is_array($trace['checks'])) ? $trace['checks'] : array();
        $checkout = array();
        $pass = 0;
        $graded = 0;
        foreach ($checks as $check) {
            $res = isset($results[$check['id']]) && is_array($results[$check['id']]) ? $results[$check['id']] : null;
            $eval = $ok ? vm_checks::evaluate($check, $res)
                : array('verdict' => vm_checks::NOTRUN, 'details' => array(), 'reason' => 'inspection impossible');
            if ($eval['verdict'] === vm_checks::PASS || $eval['verdict'] === vm_checks::FAIL) {
                $graded++;
                if ($eval['verdict'] === vm_checks::PASS) {
                    $pass++;
                }
            }
            $checkout[] = array(
                'id' => $check['id'],
                'cmd' => $check['cmd'],
                'expect' => array_map(function($e) {
                    return $e['raw'];
                }, $check['expect']),
                'verdict' => $eval['verdict'],
                'reason' => $eval['reason'],
                'details' => $eval['details'],
                'exitcode' => ($res !== null && isset($res['exitcode'])) ? (int)$res['exitcode'] : null,
                'stdout' => ($res !== null && isset($res['stdout'])) ? vm_checks::clip((string)$res['stdout'], 1500) : '',
                'stderr' => ($res !== null && isset($res['stderr'])) ? vm_checks::clip((string)$res['stderr'], 500) : '',
            );
        }

        // Script d'analyse : ses ok et ko comptent comme des vérifications.
        $scriptout = null;
        if (trim((string)$script) !== '') {
            $res = isset($results[vm_checks::SCRIPT_ID]) && is_array($results[vm_checks::SCRIPT_ID])
                ? $results[vm_checks::SCRIPT_ID] : null;
            $scriptout = $ok ? vm_checks::script_result($res) : vm_checks::script_result(null);
            if (!$ok) {
                $scriptout['reason'] = 'inspection impossible';
            }
            $graded += $scriptout['pass'] + $scriptout['fail'];
            $pass += $scriptout['pass'];
        }

        return array(
            'status' => $status,
            'claimed' => $claimed,
            'claimed_total' => count($claimed),
            'claimed_found' => $found,
            'expected' => $expect,
            'expected_found' => count(array_filter($expect, function($e) {
                return $e['found'];
            })),
            'checks' => $checkout,
            'script' => $scriptout,
            'checks_graded' => $graded,
            'checks_pass' => $pass,
            'identity' => $ok ? self::identity((string)$reporttext, $claims, $trace) : array(),
            'activity' => $ok ? self::activity($trace) : array(),
            'flags' => ($ok && isset($trace['flags'])) ? array_values((array)$trace['flags']) : array(),
        );
    }

    /**
     * Preuve figée à partir du résultat de local_proxmoxvm : statut, période,
     * et trace allégée (stockée avec la copie, réutilisée en recorrection).
     *
     * @param array $result résultat de \local_proxmoxvm\trace\api::inspect()
     * @param int   $from
     * @param int   $to
     * @return array
     */
    public static function freeze(array $result, $from, $to) {
        $status = isset($result['status']) ? (string)$result['status'] : 'error';
        $evidence = array(
            'v' => 1,
            'status' => $status,
            'message' => isset($result['message']) ? vm_checks::clip((string)$result['message'], 500) : '',
            'from' => (int)$from,
            'to' => (int)$to,
            'collectedat' => isset($result['collectedat']) ? (int)$result['collectedat'] : time(),
            'woke' => !empty($result['woke']),
            'traceid' => isset($result['traceid']) ? (int)$result['traceid'] : 0,
            'trace' => array(),
        );
        if ($status !== 'ok') {
            return $evidence;
        }
        // Commandes, sudo et paquets d'abord (2000 plus récents), le reste ensuite (500).
        $high = array();
        $low = array();
        foreach ((array)($result['events'] ?? array()) as $event) {
            $event = (array)$event;
            if (in_array($event['kind'] ?? '', array('cmd', 'sudo', 'apt'), true)) {
                $high[] = $event;
            } else {
                $low[] = $event;
            }
        }
        $events = array_merge(array_slice($high, -2000), array_slice($low, -500));
        usort($events, function($a, $b) {
            return ((int)($a['t'] ?? 0)) - ((int)($b['t'] ?? 0));
        });
        $evidence['trace'] = array(
            'vm' => (array)($result['vm'] ?? array()),
            'events' => $events,
            'untimed' => array_slice(array_values((array)($result['untimed'] ?? array())), -200),
            'histories' => array_values((array)($result['histories'] ?? array())),
            'files' => array_slice(array_values((array)($result['files'] ?? array())), -150),
            'files_total' => count((array)($result['files'] ?? array())),
            'flags' => array_values((array)($result['flags'] ?? array())),
            'stats' => (array)($result['stats'] ?? array()),
            'checks' => (array)($result['checks'] ?? array()),
            'errors' => array_slice(array_values((array)($result['errors'] ?? array())), 0, 20),
        );
        return $evidence;
    }

    // -- Commandes revendiquées dans le rapport. ---------------------------------

    /**
     * Commandes que le rapport présente comme exécutées.
     *
     * @param string $text
     * @return array [['cmd', 'norm', 'user', 'host']]
     */
    public static function extract_claims($text) {
        $claims = array();
        $seen = array();
        foreach (preg_split('/\R/u', $text) as $line) {
            $claim = self::claim_from_line($line);
            if ($claim === null) {
                continue;
            }
            $claim['norm'] = self::normalize($claim['cmd']);
            if ($claim['norm'] === '' || isset($seen[$claim['norm']])) {
                continue;
            }
            $seen[$claim['norm']] = true;
            $claims[] = $claim;
            if (count($claims) >= self::MAX_CLAIMED) {
                break;
            }
        }
        return $claims;
    }

    /**
     * Commande revendiquée par une ligne du rapport, ou null.
     *
     * @param string $line
     * @return array|null ['cmd', 'user', 'host']
     */
    public static function claim_from_line($line) {
        // Puces, citations, guillemets inversés de Markdown, espaces insécables.
        $line = str_replace(array("\xC2\xA0", "\t"), ' ', (string)$line);
        $line = preg_replace('/^\s*(?:>\s*)*(?:[-*•]\s+|\d+[.)]\s+)?`*/u', '', $line);
        $line = trim(preg_replace('/`+\s*$/u', '', $line));
        if ($line === '' || strlen($line) > 400) {
            return null;
        }

        // Invite complète : user@hôte:~$ cmd, [user@hôte ~]# cmd, (venv) user@hôte:/etc$ cmd.
        if (preg_match('/^(?:\([^)]*\)\s*)?\[?([a-z_][a-z0-9_.-]{0,31})@([a-z0-9][a-z0-9_.-]{0,62})(?:[: ][^$#\]]*)?\]?\s*[$#]\s*(.*)$/iu',
                $line, $m)) {
            $cmd = self::clean_command($m[3]);
            return $cmd === '' ? null : array('cmd' => $cmd, 'user' => strtolower($m[1]), 'host' => strtolower($m[2]));
        }

        // Invite courte : « $ cmd » ; « # cmd » seulement si c'est une commande connue
        // (sinon titre Markdown ou commentaire).
        if (preg_match('/^([$#])\s+(.+)$/u', $line, $m)) {
            $cmd = self::clean_command($m[2]);
            if ($cmd === '' || ($m[1] === '#' && !in_array(self::first_word($cmd), self::KNOWN, true))) {
                return null;
            }
            return array('cmd' => $cmd, 'user' => '', 'host' => '');
        }

        // Ligne nue qui ressemble à une commande (bloc de code).
        $cmd = self::clean_command($line);
        $tokens = preg_split('/\s+/u', $cmd);
        if (count($tokens) < 2 || count($tokens) > 15 || !in_array(self::first_word($cmd), self::KNOWN, true)) {
            return null;
        }
        if (preg_match('/(?::|\p{L}\.)$|\s:\s/u', $cmd)) {
            return null; // fin de phrase ou « : » à la française
        }
        foreach (array_slice($tokens, 1) as $token) {
            $word = strtolower(trim($token, '.,;:!?()«»"\''));
            if (in_array($word, self::STOPWORDS, true)) {
                return null;
            }
        }
        return array('cmd' => $cmd, 'user' => '', 'host' => '');
    }

    /**
     * Commande sans commentaire final ni espaces superflus.
     *
     * @param string $cmd
     * @return string
     */
    protected static function clean_command($cmd) {
        $cmd = preg_replace('/\s+#\s.*$/u', '', (string)$cmd);
        return trim(preg_replace('/\s+/u', ' ', $cmd));
    }

    /**
     * Premier mot d'une commande, sans sudo ni chemin.
     *
     * @param string $cmd
     * @return string
     */
    protected static function first_word($cmd) {
        $tokens = preg_split('/\s+/u', trim((string)$cmd));
        $first = isset($tokens[0]) ? $tokens[0] : '';
        return basename($first);
    }

    /**
     * Forme comparable d'une commande : sans sudo et ses options, nom du
     * programme sans chemin, sans guillemets, minuscules, espaces regroupés.
     *
     * @param string $cmd
     * @return string
     */
    public static function normalize($cmd) {
        $cmd = trim(preg_replace('/\s+/u', ' ', (string)$cmd));
        // sudo [-E|-H|-u user…] commande → commande (sudo -i et sudo -s restent tels quels).
        if (preg_match('/^sudo((?:\s+(?:-u\s+\S+|-[A-Za-z]+))*)\s+([^-\s].*)$/u', $cmd, $m)
                && strpos($m[1], '-i') === false && strpos($m[1], '-s') === false) {
            $cmd = $m[2];
        }
        $cmd = str_replace(array('"', "'", '`', '“', '”', '’'), '', $cmd);
        $tokens = explode(' ', $cmd);
        if ($tokens && strpos($tokens[0], '/') !== false) {
            $tokens[0] = basename($tokens[0]);
        }
        $cmd = implode(' ', $tokens);
        $cmd = function_exists('mb_strtolower') ? mb_strtolower($cmd, 'UTF-8') : strtolower($cmd);
        return trim(rtrim(trim($cmd), ';&'));
    }

    // -- Trace de la VM. -----------------------------------------------------------

    /**
     * Commandes de la trace : tapées (kit, historiques), sudo, et lignes
     * d'historique non horodatées.
     *
     * @param array $trace
     * @return array [['text', 'norm', 'tokens', 't']] (t = 0 si non horodaté)
     */
    public static function trace_commands(array $trace) {
        $out = array();
        foreach ((array)($trace['events'] ?? array()) as $event) {
            $event = (array)$event;
            $kind = (string)($event['kind'] ?? '');
            if ($kind !== 'cmd' && $kind !== 'sudo') {
                continue;
            }
            $text = (string)($event['text'] ?? '');
            if ($kind === 'sudo' && strpos($text, '[refused]') === 0) {
                continue;
            }
            $out[] = self::command_entry($text, (int)($event['t'] ?? 0));
        }
        foreach ((array)($trace['untimed'] ?? array()) as $item) {
            $item = (array)$item;
            $out[] = self::command_entry((string)($item['text'] ?? ''), 0);
        }
        return array_values(array_filter($out, function($c) {
            return $c['norm'] !== '';
        }));
    }

    /**
     * @param string $text
     * @param int    $t
     * @return array
     */
    protected static function command_entry($text, $t) {
        $norm = self::normalize($text);
        return array(
            'text' => $text,
            'norm' => $norm,
            'tokens' => array_values(array_unique(explode(' ', $norm))),
            't' => $t,
        );
    }

    /**
     * Commandes de la trace rangées par premier mot.
     *
     * @param array $commands
     * @return array premier mot => [entrées]
     */
    protected static function index(array $commands) {
        $index = array();
        foreach ($commands as $c) {
            $first = $c['tokens'] ? $c['tokens'][0] : '';
            $index[$first][] = $c;
        }
        return $index;
    }

    /**
     * Meilleure correspondance d'une commande revendiquée dans la trace.
     *
     * @param string $norm  forme normalisée
     * @param array  $index trace rangée par premier mot
     * @return array ['match' => exact|similar|untimed|none, 't' => int]
     */
    public static function match($norm, array $index) {
        $tokens = array_values(array_unique(explode(' ', $norm)));
        $first = $tokens ? $tokens[0] : '';
        if (!isset($index[$first])) {
            return array('match' => self::MATCH_NONE, 't' => 0);
        }
        $best = self::MATCH_NONE;
        $bestt = 0;
        $untimed = false;
        $rank = array(self::MATCH_NONE => 0, self::MATCH_SIMILAR => 1, self::MATCH_EXACT => 2);
        foreach ($index[$first] as $c) {
            if ($c['norm'] === $norm) {
                $kind = self::MATCH_EXACT;
            } else if (self::similar($norm, $tokens, $c)) {
                $kind = self::MATCH_SIMILAR;
            } else {
                continue;
            }
            if ($c['t'] === 0) {
                $untimed = true;
                continue;
            }
            if ($rank[$kind] > $rank[$best] || ($kind === $best && $c['t'] < $bestt)) {
                $best = $kind;
                $bestt = $c['t'];
            }
        }
        if ($best === self::MATCH_NONE && $untimed) {
            return array('match' => self::MATCH_UNTIMED, 't' => 0);
        }
        return array('match' => $best, 't' => $bestt);
    }

    /**
     * Deux commandes de même programme se ressemblent-elles assez ?
     * (jetons communs ≥ 80 %, ou l'une prolonge l'autre : OCR coupé.)
     *
     * @param string $norm
     * @param array  $tokens
     * @param array  $c entrée de la trace
     * @return bool
     */
    protected static function similar($norm, array $tokens, array $c) {
        $common = count(array_intersect($tokens, $c['tokens']));
        $size = max(count($tokens), count($c['tokens']));
        if ($size > 1 && $common / $size >= self::SIMILARITY) {
            return true;
        }
        $short = (strlen($norm) <= strlen($c['norm'])) ? $norm : $c['norm'];
        $long = ($short === $norm) ? $c['norm'] : $norm;
        return strlen($short) >= 12 && strpos($long, $short) === 0;
    }

    /**
     * Trace attendue trouvée dans les commandes ? Renvoie l'heure de la
     * première occurrence horodatée (0 si non horodatée), ou null.
     *
     * @param array $item     ['type' => fragment|regex, 'value']
     * @param array $commands
     * @return int|null
     */
    public static function find_expected(array $item, array $commands) {
        $found = null;
        if ($item['type'] === 'regex') {
            $pattern = vm_checks::regex($item['value']);
            if ($pattern === null) {
                return null;
            }
        } else {
            $needle = self::normalize($item['value']);
            if ($needle === '') {
                return null;
            }
        }
        foreach ($commands as $c) {
            $hit = ($item['type'] === 'regex')
                ? (preg_match($pattern, $c['text']) === 1 || preg_match($pattern, $c['norm']) === 1)
                : strpos($c['norm'], $needle) !== false;
            if (!$hit) {
                continue;
            }
            if ($c['t'] > 0 && ($found === null || $found === 0 || $c['t'] < $found)) {
                $found = $c['t'];
            } else if ($found === null) {
                $found = 0;
            }
        }
        return $found;
    }

    // -- Identité et activité. -----------------------------------------------------

    /**
     * Écarts d'identité entre les invites du rapport et la VM.
     *
     * @param string $text
     * @param array  $claims
     * @param array  $trace
     * @return array
     */
    protected static function identity($text, array $claims, array $trace) {
        $vm = (array)($trace['vm'] ?? array());
        $hostname = strtolower((string)($vm['hostname'] ?? ''));
        $short = strtok($hostname, '.');
        $users = array_map('strtolower', (array)($vm['users'] ?? array()));
        $ips = array_values(array_map('strval', (array)($vm['ips'] ?? array())));

        $hosts = array();
        $foreignhosts = array();
        $reportusers = array();
        $foreignusers = array();
        foreach ($claims as $claim) {
            if ($claim['host'] !== '') {
                $hosts[$claim['host']] = true;
                $hshort = strtok($claim['host'], '.');
                if ($hostname !== '' && $claim['host'] !== $hostname && $hshort !== $short
                        && $claim['host'] !== 'localhost') {
                    $foreignhosts[$claim['host']] = true;
                }
            }
            if ($claim['user'] !== '') {
                $reportusers[$claim['user']] = true;
                if ($users && !in_array($claim['user'], $users, true)) {
                    $foreignusers[$claim['user']] = true;
                }
            }
        }
        $ipinreport = false;
        foreach ($ips as $ip) {
            if ($ip !== '' && preg_match('/(?<![\d.])' . preg_quote($ip, '/') . '(?![\d])/', $text)) {
                $ipinreport = true;
                break;
            }
        }
        return array(
            'hostname' => $hostname,
            'ips' => $ips,
            'users' => $users,
            'report_hosts' => array_keys($hosts),
            'foreign_hosts' => array_keys($foreignhosts),
            'report_users' => array_keys($reportusers),
            'foreign_users' => array_keys($foreignusers),
            'vm_ip_in_report' => $ipinreport,
        );
    }

    /**
     * Profil d'activité de la période.
     *
     * @param array $trace
     * @return array
     */
    protected static function activity(array $trace) {
        $times = array();
        foreach ((array)($trace['events'] ?? array()) as $event) {
            $event = (array)$event;
            if (($event['kind'] ?? '') === 'cmd' && !empty($event['t'])) {
                $times[] = (int)$event['t'];
            }
        }
        sort($times);
        $days = array();
        foreach ($times as $t) {
            $days[date('Y-m-d', $t)] = true;
        }
        return array(
            'commands' => count($times),
            'first' => $times ? $times[0] : 0,
            'last' => $times ? $times[count($times) - 1] : 0,
            'days' => count($days),
            'untimed' => count((array)($trace['untimed'] ?? array())),
        );
    }
}
