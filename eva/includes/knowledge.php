<?php
/**
 * Eva - knowledge retrieval from MySQL.
 *
 * Only RELEVANT rows are fetched for each question (FULLTEXT first, LIKE scoring as fallback).
 * The whole database is never sent to Groq. A few short "pinned" rows are always included.
 */
declare(strict_types=1);

const EVA_STOPWORDS = [
    'the', 'and', 'for', 'are', 'you', 'your', 'yours', 'can', 'how', 'what', 'which', 'who', 'whom', 'why', 'when',
    'where', 'does', 'did', 'have', 'has', 'had', 'with', 'this', 'that', 'these', 'those', 'from', 'about', 'please',
    'hello', 'thanks', 'thank', 'yes', 'not', 'but', 'any', 'our', 'out', 'get', 'got', 'want', 'need', 'like',
    'would', 'could', 'should', 'will', 'just', 'also', 'there', 'their', 'they', 'them', 'then', 'than', 'its',
    'was', 'were', 'been', 'being', 'into', 'some', 'more', 'very', 'much', 'many', 'tell', 'give', 'know', 'let',
    'see', 'say', 'ask', 'may', 'one', 'all', 'too', 'here', 'hey', 'okay', 'well', 'really', 'something', 'someone',
    'don', 'doesn', 'isn', 'myself', 'mine', 'his', 'her', 'she', 'him', 'let', 'make', 'made', 'use', 'using',
];

/** Lower-case alphanumeric tokens (3+ chars), stop-words removed, plural 's' stripped, unique. */
function eva_tokenize(string $text, int $max = 12): array
{
    preg_match_all('/[a-z0-9]{3,}/', mb_strtolower($text), $m);
    $out = [];
    foreach ($m[0] as $w) {
        if (in_array($w, EVA_STOPWORDS, true)) {
            continue;
        }
        $len = strlen($w);
        if ($len > 4 && substr($w, -1) === 's' && substr($w, -2) !== 'ss' && substr($w, -2) !== 'is' && substr($w, -2) !== 'us') {
            $w = substr($w, 0, -1);
        }
        $out[$w] = true;
        if (count($out) >= $max) {
            break;
        }
    }
    return array_keys($out);
}

/** Last two visitor messages -> search tokens (follow-ups like "and the price?" keep context). */
function eva_query_tokens(array $messages): array
{
    $users = [];
    foreach (array_reverse($messages) as $m) {
        if ($m['role'] === 'user') {
            $users[] = $m['content'];
            if (count($users) === 2) {
                break;
            }
        }
    }
    $tokens = eva_tokenize($users[0] ?? '');
    if (count($tokens) < 5 && isset($users[1])) {
        $tokens = array_values(array_unique(array_merge($tokens, eva_tokenize($users[1], 8))));
    }
    return array_slice($tokens, 0, 14);
}

/**
 * Generic ranked search of one table.
 *
 * @param array<string,int> $columns column => weight (also used for MATCH() and LIKE)
 * @return array<int, array<string,mixed>>
 */
function eva_search_table(PDO $pdo, string $table, array $columns, array $select, array $tokens, int $limit, string $extraWhere = ''): array
{
    if ($tokens === [] || $limit <= 0) {
        return [];
    }
    $driver  = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $selects = implode(', ', $select);
    $where   = "status = 'active'" . ($extraWhere !== '' ? ' AND ' . $extraWhere : '');

    // 1) MySQL / MariaDB FULLTEXT (boolean mode avoids the 50% natural-language threshold on tiny tables).
    if ($driver === 'mysql') {
        try {
            $match = 'MATCH(' . implode(', ', array_keys($columns)) . ') AGAINST (%s IN BOOLEAN MODE)';
            $query = implode(' ', array_map(static fn($t) => $t . '*', $tokens));
            $sql   = "SELECT $selects, " . sprintf($match, ':q1') . " AS score FROM $table WHERE $where AND " . sprintf($match, ':q2')
                   . ' ORDER BY score DESC LIMIT ' . (int) $limit;
            $st = $pdo->prepare($sql);
            $st->execute([':q1' => $query, ':q2' => $query]);
            $rows = $st->fetchAll();
            if ($rows) {
                return $rows;
            }
        } catch (PDOException $e) {
            // FULLTEXT index missing or unsupported: fall through to LIKE scoring.
        }
    }

    // 2) LIKE candidates, scored in PHP (portable, also used when FULLTEXT finds nothing).
    $conds  = [];
    $params = [];
    foreach ($tokens as $t) {
        foreach (array_keys($columns) as $col) {
            $conds[]  = "$col LIKE ?";
            $params[] = '%' . $t . '%';
        }
    }
    $sql = "SELECT $selects FROM $table WHERE $where AND (" . implode(' OR ', $conds) . ') LIMIT 80';
    $st  = $pdo->prepare($sql);
    $st->execute($params);

    $scored = [];
    foreach ($st->fetchAll() as $row) {
        $score = 0;
        foreach ($columns as $col => $weight) {
            $hay = mb_strtolower((string) ($row[$col] ?? ''));
            foreach ($tokens as $t) {
                $score += $weight * min(3, substr_count($hay, $t));
            }
        }
        if ($score > 0) {
            $row['score'] = $score;
            $scored[]     = $row;
        }
    }
    usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scored, 0, $limit);
}

/**
 * Retrieves the knowledge needed for this conversation.
 *
 * @return array{pinned:array, entries:array, courses:array, faqs:array}
 * @throws EvaException db_unavailable
 */
function eva_retrieve_knowledge(array $cfg, array $messages): array
{
    $pdo    = eva_db($cfg);
    $tokens = eva_query_tokens($messages);

    $lastUser = '';
    foreach (array_reverse($messages) as $m) {
        if ($m['role'] === 'user') {
            $lastUser = mb_strtolower($m['content']);
            break;
        }
    }

    try {
        $pinned = $pdo->query("SELECT title, content FROM knowledge_base WHERE status = 'active' AND is_pinned = 1 ORDER BY id")->fetchAll();

        $entries = eva_search_table(
            $pdo, 'knowledge_base',
            ['title' => 3, 'keywords' => 3, 'content' => 1],
            ['title', 'content'], $tokens, $cfg['kb_limit'], 'is_pinned = 0'
        );

        // Course / learning / recommendation questions -> give the whole (compact) course list with links.
        if (preg_match('/\b(courses?|catalog(ue)?|classes|learn(ing)?|teach(es|ing)?|skills?|offers?|offering|offered|available|recommend\w*|suggest\w*|which\s+one|where\s+(do|should)\s+i\s+start|start\s+with|programmes?|programs?|roadmaps?)\b/', $lastUser)) {
            $courses = $pdo->query("SELECT course_name, description, url FROM courses WHERE status = 'active' ORDER BY sort_order, id")->fetchAll();
        } else {
            $courses = eva_search_table(
                $pdo, 'courses',
                ['course_name' => 3, 'keywords' => 3, 'description' => 1],
                ['course_name', 'description', 'url'], $tokens, $cfg['course_limit']
            );
        }

        $faqs = eva_search_table(
            $pdo, 'faqs',
            ['question' => 3, 'keywords' => 3, 'answer' => 1],
            ['question', 'answer'], $tokens, $cfg['faq_limit']
        );
    } catch (PDOException $e) {
        eva_log($cfg, 'Knowledge query failed: ' . $e->getMessage());
        throw new EvaException('db_unavailable', 'Knowledge service is temporarily unavailable.', 503, [], $e);
    }

    return ['pinned' => $pinned, 'entries' => $entries, 'courses' => $courses, 'faqs' => $faqs];
}

/**
 * Minimal built-in knowledge used ONLY when the database cannot be reached, so Eva can still
 * answer safely with the confirmed facts instead of failing completely.
 */
function eva_fallback_knowledge(array $cfg): array
{
    $L  = $cfg['links'];
    return [
        'pinned' => [
            ['title' => 'Crypto Evangelist Hub overview', 'content' => 'Crypto Evangelist Hub (' . $cfg['site_url'] . ') is a free-first learning platform offering practical digital-skills courses, roadmaps (learning paths), quizzes, certificates of completion, a job board and grants, challenges and scholarships information. Learners create an account, enrol in a course, complete the lessons and any quiz, and earn a certificate where available.'],
            ['title' => 'Support and contact', 'content' => 'Support: the Help Center chat on the platform; official contacts are added automatically only when you cannot resolve a question (never write them yourself). Email ' . $cfg['support_email'] . ' is for partnership enquiries. When contacting support include the account email, course and lesson name, what happened, any error message, device, browser or installed app, and a screenshot. Never send a password or verification code to anyone.'],
            ['title' => 'Password and login', 'content' => 'Password recovery: ' . $L['password_reset'] . ' . Check inbox, spam, promotions and that the email is correct; wait a few minutes before requesting another reset. If still stuck, contact support with the account email. Never share a password.'],
            ['title' => 'Important links', 'content' => 'Courses: ' . $L['courses'] . ' | Dashboard: ' . $L['dashboard'] . ' | My courses: ' . $L['my_courses'] . ' | Job board: ' . $L['jobs'] . ' | Grants and challenges: ' . $L['grants'] . ' | Scholarships: ' . $L['scholarships']],
            ['title' => 'Pricing policy', 'content' => 'The core learning experience is free: learners can create an account, enrol in available free courses, watch lessons and earn available certificates without a course fee. Optional premium programmes may be introduced in future but would not remove access to free learning. No prices are confirmed.'],
            ['title' => 'No guarantees', 'content' => 'Crypto Evangelist Hub cannot guarantee jobs, internships, scholarships, grants or selection. Completing a course may make a learner eligible to apply but does not guarantee selection.'],
            ['title' => 'Unconfirmed information', 'content' => 'Course durations, instructors, start dates, prices, grant amounts and deadlines are NOT confirmed here. Say this needs confirmation from support.'],
        ],
        'entries' => [],
        'courses' => [
            ['course_name' => 'Cybersecurity Fundamentals for Beginners', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=25'],
            ['course_name' => 'Practical Cybersecurity & Ethical Hacking Basics', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=31'],
            ['course_name' => 'EXCEL Mastery: From Basics To Brilliance', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=21'],
            ['course_name' => 'SQL Mastery: From Basics To Brilliance', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=23'],
            ['course_name' => 'Power BI for Data Analysis & Business Intelligence', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=29'],
            ['course_name' => 'Practical AI Skills For Entrepreneurs', 'description' => '', 'url' => 'https://cryptoevangelist.ai/course-details?id=22'],
        ],
        'faqs' => [],
    ];
}

/**
 * Every URL that appears in the knowledge Eva was given (plus the configured official links).
 * The reply cleaner only lets these links through.
 *
 * @return array<int,string> normalised URLs (no trailing slash)
 */
function eva_collect_urls(array $cfg, array $knowledge): array
{
    $urls = array_values((array) ($cfg['links'] ?? []));
    $urls[] = (string) $cfg['site_url'];
    $urls[] = (string) $cfg['whatsapp_url'];
    $walk = static function ($v) use (&$walk, &$urls): void {
        if (is_array($v)) {
            foreach ($v as $x) { $walk($x); }
        } elseif (is_string($v) && preg_match_all('~https?://[^\s<>"\')\]|]+~i', $v, $m)) {
            foreach ($m[0] as $u) { $urls[] = $u; }
        }
    };
    $walk($knowledge);
    $out = [];
    foreach ($urls as $u) {
        $u = (string) $u;
        while ($u !== '' && strpos('.,;:!?', substr($u, -1)) !== false) { $u = substr($u, 0, -1); }
        if ($u !== '') { $out[rtrim($u, '/')] = true; }
    }
    return array_keys($out);
}
