<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required']);
    exit;
}

function fetch_json($url, $timeoutSeconds = 8)
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERAGENT => 'NexusFactCheck/1.0',
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err || $status >= 400 || !$raw) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function extract_numbers($text)
{
    if (!preg_match_all('/\d+(?:[.,]\d+)?/', $text, $m)) return [];
    return array_map(function ($n) {
        return (float) str_replace(',', '.', $n);
    }, $m[0]);
}

$input = json_decode(file_get_contents('php://input'), true);
$claim = trim((string)($input['claim'] ?? ''));
$topic = trim((string)($input['topic'] ?? ''));
$source = trim((string)($input['source'] ?? ''));

if ($claim === '') {
    http_response_code(400);
    echo json_encode(['error' => 'claim required']);
    exit;
}

$query = urlencode($claim . ' ' . $topic . ' Deutschland');

$ddg = fetch_json("https://api.duckduckgo.com/?q={$query}&format=json&no_html=1&skip_disambig=1");
$wiki = fetch_json("https://de.wikipedia.org/w/api.php?action=query&list=search&srsearch={$query}&utf8=&format=json&origin=*");

$evidenceText = '';
$citations = [];
$reasons = [];
$score = 45;

if ($ddg) {
    $abstract = trim((string)($ddg['AbstractText'] ?? ''));
    if ($abstract !== '') {
        $evidenceText .= ' ' . $abstract;
        $score += 8;
        if (!empty($ddg['AbstractURL'])) {
            $citations[] = [
                'title' => 'DuckDuckGo Abstract',
                'url' => $ddg['AbstractURL'],
            ];
        }
    }
    if (!empty($ddg['RelatedTopics']) && is_array($ddg['RelatedTopics'])) {
        $count = 0;
        foreach ($ddg['RelatedTopics'] as $topicItem) {
            if ($count >= 4) break;
            if (isset($topicItem['Text'])) {
                $evidenceText .= ' ' . $topicItem['Text'];
                if (!empty($topicItem['FirstURL'])) {
                    $citations[] = [
                        'title' => mb_substr(strip_tags($topicItem['Text']), 0, 90),
                        'url' => $topicItem['FirstURL'],
                    ];
                }
                $count++;
            }
            if (isset($topicItem['Topics']) && is_array($topicItem['Topics'])) {
                foreach ($topicItem['Topics'] as $sub) {
                    if ($count >= 4) break;
                    if (!empty($sub['Text'])) {
                        $evidenceText .= ' ' . $sub['Text'];
                        if (!empty($sub['FirstURL'])) {
                            $citations[] = [
                                'title' => mb_substr(strip_tags($sub['Text']), 0, 90),
                                'url' => $sub['FirstURL'],
                            ];
                        }
                        $count++;
                    }
                }
            }
        }
    }
}

if ($wiki && isset($wiki['query']['search']) && is_array($wiki['query']['search'])) {
    $hits = $wiki['query']['search'];
    if (count($hits) > 0) {
        $score += 10;
        $reasons[] = 'Wikipedia liefert relevante Treffer zur Aussage';
        $top = array_slice($hits, 0, 3);
        foreach ($top as $h) {
            $snippet = trim(strip_tags((string)($h['snippet'] ?? '')));
            if ($snippet !== '') $evidenceText .= ' ' . $snippet;
            $title = (string)($h['title'] ?? 'Wikipedia');
            $citations[] = [
                'title' => 'Wikipedia: ' . $title,
                'url' => 'https://de.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title)),
            ];
        }
    }
}

if ($source !== '') {
    $score += 10;
    $reasons[] = 'Beitrag enthält eine angegebene Quelle';
    $citations[] = ['title' => 'User-Quelle', 'url' => $source];
} else {
    $reasons[] = 'Keine Primärquelle im Beitrag angegeben';
}

$claimNumbers = extract_numbers($claim);
$evNumbers = extract_numbers($evidenceText);
if (count($claimNumbers) > 0 && count($evNumbers) > 0) {
    $c = $claimNumbers[0];
    $nearest = $evNumbers[0];
    foreach ($evNumbers as $n) {
        if (abs($n - $c) < abs($nearest - $c)) $nearest = $n;
    }
    $dev = $c == 0 ? 1 : abs($nearest - $c) / max(abs($c), 1);
    if ($dev <= 0.15) {
        $score += 15;
        $reasons[] = "Genannte Zahl ist mit externen Treffern konsistent (~{$nearest})";
    } elseif ($dev > 0.5) {
        $score -= 30;
        $reasons[] = "Möglicher Widerspruch: behauptet {$c}, externe Treffer eher bei ~{$nearest}";
    } else {
        $reasons[] = 'Zahlenlage uneindeutig';
    }
}

if (mb_strlen(trim($evidenceText)) < 100) {
    $score -= 12;
    $reasons[] = 'Zu wenig belastbare Evidenz im Web gefunden';
} else {
    $score += 8;
    $reasons[] = 'Mehrere externe Evidenz-Snippets gefunden';
}

$score = max(0, min(100, $score));
$verdict = 'unbelegt';
if ($score >= 75) $verdict = 'plausibel';
elseif ($score >= 50) $verdict = 'teilweise belegt';
elseif ($score < 30) $verdict = 'widersprochen';

echo json_encode([
    'ok' => true,
    'verdict' => $verdict,
    'score' => $score,
    'reasons' => array_values(array_slice(array_unique($reasons), 0, 5)),
    'citations' => array_values(array_slice($citations, 0, 5)),
]);

