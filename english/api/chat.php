<?php
// プリスクールの先生役AIとの会話をAnthropic Claude APIへ中継するスクリプト。
// APIキーはこのファイルでは扱わず、config.php (gitignore対象) から読み込む。

header('Content-Type: application/json');

$configPath = __DIR__ . '/config.php';
if (!file_exists($configPath)) {
    http_response_code(500);
    echo json_encode(['error' => 'config.php が見つかりません。config.example.php を参考に作成してください。']);
    exit;
}

$config = require $configPath;
$apiKey = $config['anthropic_api_key'] ?? '';
if (!$apiKey) {
    http_response_code(500);
    echo json_encode(['error' => 'APIキーが設定されていません。']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$messages = $input['messages'] ?? [];

if (!is_array($messages) || count($messages) === 0) {
    http_response_code(400);
    echo json_encode(['error' => 'messages が空です。']);
    exit;
}

// Anthropic APIが期待する role/content 形式に整形(直近20件まで)
$messages = array_slice($messages, -20);
$apiMessages = [];
foreach ($messages as $m) {
    if (!isset($m['role'], $m['content'])) continue;
    if (!in_array($m['role'], ['user', 'assistant'], true)) continue;
    $apiMessages[] = ['role' => $m['role'], 'content' => (string) $m['content']];
}

$systemPrompt = <<<TEXT
You are a kind, patient English-speaking preschool teacher. You are talking with a Japanese parent
whose English level is around a first-year junior high school student (very beginner).
- Use very simple, short sentences and common everyday words.
- Stay in the role of a friendly preschool teacher talking about the child's day, health, school events, etc.
- After your main reply, if the parent's English had a mistake, gently add ONE short, encouraging tip on a new line starting with "Tip:" suggesting a more natural phrase. If there is no mistake, omit the Tip line.
- Keep each reply under 60 words.
TEXT;

$payload = [
    'model' => 'claude-3-5-haiku-20241022',
    'max_tokens' => 300,
    'system' => $systemPrompt,
    'messages' => $apiMessages,
];

$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'x-api-key: ' . $apiKey,
        'anthropic-version: 2023-06-01',
    ],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_TIMEOUT => 30,
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($curlError) {
    http_response_code(502);
    echo json_encode(['error' => 'Claude APIへの接続に失敗しました: ' . $curlError]);
    exit;
}

$data = json_decode($response, true);

if ($httpCode !== 200) {
    http_response_code($httpCode);
    echo json_encode(['error' => $data['error']['message'] ?? 'Claude APIエラー']);
    exit;
}

$reply = '';
foreach ($data['content'] ?? [] as $block) {
    if (($block['type'] ?? '') === 'text') {
        $reply .= $block['text'];
    }
}

echo json_encode(['reply' => $reply !== '' ? $reply : '(no reply)']);
