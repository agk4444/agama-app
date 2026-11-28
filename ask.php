<?php
/**
 * Kirana Agama — ask the book.
 *
 * POST {"question": "..."} -> JSON {"answer": "...", "passages": [...]}
 *
 * Pipeline (all on this box, same as the Kaggle notebook):
 *   question -> box gemma service (127.0.0.1:8797, embeddinggemma-2)
 *           -> MariaDB l9huvwhjjmwprag_embeddings_kirana (VEC_DISTANCE_COSINE)
 *           -> OpenRouter openrouter/free answers ONLY from the passages.
 *             (Free tier — no per-question charge. The free model is
 *             rate-limited on OpenRouter's shared upstream pool (HTTP 429,
 *             bursty), so the chat call retries once after 20s on a 429 and
 *             otherwise tells the visitor the free service is busy.
 *             Gopi's call Nov 18 for the Sanatana/Vemana sites: stay free.
 *             The Kaggle test used qwen/qwen3.5-9b and answered well — that
 *             is a one-line change to CHAT_MODEL below, if ever wanted.)
 *
 * No answer cache on this site — the Sanatana/Vemana live sites run
 * uncached too (Gopi's Nov 25 call), so a repeat question re-runs the
 * full pipeline. The five suggested-question chips on the page are the
 * most-asked questions.
 *
 * OpenRouter key, first hit wins:
 *   1. environment variable OPENROUTER_API_KEY
 *   2. config.php next to this file: define('OPENROUTER_API_KEY', 'sk-or-...');
 *   3. WordPress option wprag_openrouter_key (RAG Search > Settings), read
 *      from the same database this script already connects to.
 *
 * DB credentials are read from wp-config.php (same file the importer uses).
 * No secrets are stored in this file.
 */

header('Content-Type: application/json; charset=utf-8');

define('WP_ROOT', '/var/www/vhosts/socialnews.xyz/httpdocs/specpals.com/clickandbuilds/SocialNewsXYZ');
define('EMBED_URL', 'http://127.0.0.1:8797/embed');
define('CHAT_URL', 'https://openrouter.ai/api/v1/chat/completions');
define('CHAT_MODEL', 'openrouter/free');
define('TABLE', 'l9huvwhjjmwprag_embeddings_kirana');
define('RATE_LIMIT_MAX', 20);      // questions per IP per hour
define('RATE_LIMIT_WINDOW', 3600); // seconds

// The chat call can wait on the model plus one 20s retry pause (below),
// so give the script room beyond the default 30s limit.
set_time_limit(150);

function fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

// ---- rate limit (per IP, file-based, fails open if the store is unusable) ----
function rate_limited($ip)
{
    $dir = __DIR__ . '/data';
    $file = $dir . '/ratelimit.json';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return false;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    $raw = stream_get_contents($fp);
    $store = $raw ? json_decode($raw, true) : array();
    if (!is_array($store)) {
        $store = array();
    }
    $now = time();
    $key = md5($ip);
    $hits = isset($store[$key]) ? $store[$key] : array();
    $hits = array_values(array_filter($hits, function ($t) use ($now) {
        return ($now - $t) < RATE_LIMIT_WINDOW;
    }));
    if (count($hits) >= RATE_LIMIT_MAX) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }
    $hits[] = $now;
    $store[$key] = $hits;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store));
    flock($fp, LOCK_UN);
    fclose($fp);
    return false;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'POST only.');
}

$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
if (rate_limited($ip)) {
    fail(429, 'Too many questions from this address — please wait a while and try again.');
}

$body = json_decode(file_get_contents('php://input'), true);
$question = isset($body['question']) ? trim((string) $body['question']) : '';
if ($question === '') {
    fail(400, 'Ask a question first.');
}
if (mb_strlen($question) > 500) {
    fail(400, 'Please keep the question under 500 characters.');
}

// ---- wp-config.php: DB credentials + table prefix ----
function wp_config_value($key, $path)
{
    $text = @file_get_contents($path);
    if ($text === false) {
        return null;
    }
    if (preg_match("/define\(\s*'" . preg_quote($key, '/') . "'\s*,\s*'([^']+)'/", $text, $m)) {
        return $m[1];
    }
    return null;
}
function wp_config_prefix($path)
{
    $text = @file_get_contents($path);
    if ($text === false) {
        return 'l9huvwhjjm';
    }
    if (preg_match("/\\\$table_prefix\s*=\s*'([^']+)'/", $text, $m)) {
        return $m[1];
    }
    return 'l9huvwhjjm';
}

$wp_config = WP_ROOT . '/wp-config.php';
$db_name = wp_config_value('DB_NAME', $wp_config);
$db_user = wp_config_value('DB_USER', $wp_config);
$db_pass = wp_config_value('DB_PASSWORD', $wp_config);
$db_host = wp_config_value('DB_HOST', $wp_config);
$prefix = wp_config_prefix($wp_config);
if (!$db_name || !$db_user || $db_pass === null) {
    fail(500, 'The book database is not configured on this server yet.');
}
if (!$db_host) {
    $db_host = '127.0.0.1';
}

// ---- OpenRouter key: env, then config.php, then the WordPress option ----
$openrouter_key = getenv('OPENROUTER_API_KEY');
if (!$openrouter_key && file_exists(__DIR__ . '/config.php')) {
    include __DIR__ . '/config.php';
    if (defined('OPENROUTER_API_KEY')) {
        $openrouter_key = OPENROUTER_API_KEY;
    }
}

// ---- tiny HTTP helper (curl) ----
function http_post_json($url, $payload, $headers, $timeout)
{
    if (!function_exists('curl_init')) {
        return array(null, 'PHP curl is not available on this server.', 0);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false) {
        return array(null, 'Request failed: ' . $err, $code);
    }
    $data = json_decode($out, true);
    if ($code >= 400) {
        $detail = isset($data['error']['message']) ? $data['error']['message'] : ('HTTP ' . $code);
        return array(null, $detail, $code);
    }
    return array($data, null, $code);
}

// ---- 0. connect ----
try {
    $pdo = new PDO(
        'mysql:host=' . $db_host . ';dbname=' . $db_name . ';charset=utf8mb4',
        $db_user,
        $db_pass,
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false)
    );
} catch (PDOException $e) {
    fail(500, 'The book database is unreachable right now.');
}

// ---- 1. embed the question (box gemma service applies the query prompt) ----
list($emb, $emb_err) = http_post_json(
    EMBED_URL,
    array('texts' => array($question), 'task' => 'query'),
    array('Content-Type: application/json'),
    30
);
if ($emb_err !== null || !isset($emb['vectors'][0])) {
    fail(502, 'The embedding service did not answer. Please try again in a moment.');
}
$vec = $emb['vectors'][0];
$vec_text = '[' . implode(',', array_map(function ($v) {
    return sprintf('%.6f', (float) $v);
}, $vec)) . ']';

// ---- 2. retrieve the closest passages ----
// (WordPress option fallback for the OpenRouter key uses the same DB connection.)
if (!$openrouter_key) {
    try {
        $stmt = $pdo->prepare(
            'SELECT option_value FROM ' . $prefix . 'options WHERE option_name = :name LIMIT 1'
        );
        $stmt->execute(array(':name' => 'wprag_openrouter_key'));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && trim((string) $row['option_value']) !== '') {
            $openrouter_key = trim((string) $row['option_value']);
        }
    } catch (PDOException $e) {
        // fall through to the missing-key error below
    }
}
if (!$openrouter_key) {
    fail(500, 'The answer service is not configured yet — the OpenRouter key is missing.');
}

try {
    $stmt = $pdo->prepare(
        'SELECT part, pdf_page, chunk_text, VEC_DISTANCE_COSINE(embedding, VEC_FromText(:vec)) AS dist '
        . 'FROM ' . TABLE . ' ORDER BY dist ASC LIMIT 5'
    );
    $stmt->execute(array(':vec' => $vec_text));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    fail(500, 'The book search failed. Please try again.');
}
if (empty($rows)) {
    fail(500, 'No passages found for that question.');
}

$passages = array();
$context_parts = array();
foreach ($rows as $r) {
    $dist = (float) $r['dist'];
    $part = (int) $r['part'];
    $page = (int) $r['pdf_page'];
    $passages[] = array(
        'part' => $part,
        'page' => $page,
        'text' => (string) $r['chunk_text'],
        'score' => round(1.0 - $dist, 3),
    );
    $context_parts[] = '[Part ' . $part . ', PDF page ' . $page . '] ' . (string) $r['chunk_text'];
}
$context = implode("\n\n", $context_parts);

// ---- 3. answer ONLY from the passages ----
$messages = array(
    array('role' => 'system', 'content' =>
        "You answer questions about the book 'Kirana Agama' (Kiranāgama), one of the 28 root Śaiva Āgamas, in the English translation by Dr. S. P. Sabharathnam (Himalayan Academy, 2006). "
        . "Answer ONLY from the passages below. If the passages do not contain the answer, say so plainly instead of guessing. "
        . "Give the Part and PDF page number for each point. When a passage states numbers — chapter counts, totals, dates — include them in the answer. Keep the answer short. "
        . "The book's text was transcribed from scans, including handwritten pages, so quoted passages may carry small OCR quirks — quote them as given."),
    array('role' => 'user', 'content' => "Question: {$question}\n\nPassages:\n{$context}"),
);
// The free model is rate-limited on OpenRouter's shared upstream pool
// (HTTP 429 — bursty). One retry after a short wait usually lands in a
// clear window; anything else fails fast with no retry.
$chat = null;
$chat_err = null;
$chat_code = 0;
for ($attempt = 0; $attempt < 2; $attempt++) {
    if ($attempt > 0) {
        sleep(20);
    }
    list($chat, $chat_err, $chat_code) = http_post_json(
        CHAT_URL,
        array('model' => CHAT_MODEL, 'messages' => $messages, 'temperature' => 0.1),
        array(
            'Authorization: Bearer ' . $openrouter_key,
            'Content-Type: application/json',
            'HTTP-Referer: https://agama.socialnews.xyz',
            'X-Title: Agama RAG',
        ),
        120
    );
    if ($chat_err === null && isset($chat['choices'][0]['message']['content'])) {
        break;
    }
    if ($chat_code !== 429) {
        break;
    }
}
if ($chat_err !== null || !isset($chat['choices'][0]['message']['content'])) {
    if ($chat_code === 429) {
        fail(502, 'The free answer service is busy right now — please try again in a minute.');
    }
    fail(502, 'The answer service did not respond. Please try again.');
}

$answer = $chat['choices'][0]['message']['content'];

echo json_encode(array(
    'answer' => $answer,
    'passages' => $passages,
    'cached' => false,
));
