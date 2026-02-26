<?php
// ============================================================
//  SandboxVIP | Backend PHP
//  pending_vips.php
//  Recebe webhook do Mercado Pago e fila VIPs para ativar
// ============================================================

define('SECRET_KEY', 'MUDE_ESTA_CHAVE_SECRETA_123'); // MESMA DO sv_vip.lua
define('DB_FILE',    __DIR__ . '/vip_queue.json');
define('MP_TOKEN',   'TEST-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx'); // seu token MP

// ── CORS ────────────────────────────────────────────────────
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$method = $_SERVER['REQUEST_METHOD'];

// ── GET: servidor buscando VIPs pendentes ────────────────────
if ($method === 'GET') {
    $secret = $_GET['secret'] ?? '';
    if ($secret !== SECRET_KEY) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }

    $queue = loadQueue();
    $pending = array_filter($queue, fn($v) => $v['status'] === 'pending');
    
    // Mark as sent
    foreach ($pending as $id => &$entry) {
        $queue[$id]['status'] = 'sent';
    }
    saveQueue($queue);

    echo json_encode(['vips' => array_values($pending)]);
    exit;
}

// ── POST: webhook do Mercado Pago ────────────────────────────
if ($method === 'POST') {
    $body = file_get_contents('php://input');
    $data = json_decode($body, true);

    // Log para debug
    file_put_contents(__DIR__ . '/webhook_log.txt', date('Y-m-d H:i:s') . ' | ' . $body . "\n", FILE_APPEND);

    // Verificar evento
    $type = $data['type'] ?? $data['action'] ?? '';
    $id   = $data['data']['id'] ?? $data['id'] ?? null;

    if ($type !== 'payment' && $type !== 'payment.updated') {
        echo json_encode(['ok' => true, 'note' => 'evento ignorado']);
        exit;
    }

    // Buscar detalhes do pagamento na API do MP
    $payment = fetchMPPayment($id);
    if (!$payment) {
        echo json_encode(['error' => 'pagamento não encontrado']);
        exit;
    }

    if ($payment['status'] !== 'approved') {
        echo json_encode(['ok' => true, 'note' => 'pagamento não aprovado ainda: ' . $payment['status']]);
        exit;
    }

    // Extrair dados do pagamento
    // Os dados do pedido devem vir em external_reference no formato: steamid|rank|days
    $ref  = $payment['external_reference'] ?? '';
    $parts = explode('|', $ref);
    if (count($parts) < 3) {
        echo json_encode(['error' => 'external_reference inválido: ' . $ref]);
        exit;
    }

    $steamid = trim($parts[0]);
    $rank    = trim($parts[1]);
    $days    = (int) trim($parts[2]);
    $amount  = $payment['transaction_amount'] ?? 0;

    // Validar rank
    $validRanks = ['silver', 'gold', 'diamond', 'mvp'];
    if (!in_array($rank, $validRanks)) {
        echo json_encode(['error' => 'rank inválido: ' . $rank]);
        exit;
    }

    // Enfileirar para o servidor Gmod buscar
    $queue = loadQueue();
    $queue[] = [
        'steamid'    => $steamid,
        'rank'       => $rank,
        'days'       => $days,
        'amount'     => $amount,
        'payment_id' => $id,
        'status'     => 'pending',
        'created_at' => date('Y-m-d H:i:s'),
    ];
    saveQueue($queue);

    // Retornar 200 pro MP
    echo json_encode(['ok' => true, 'queued' => true]);
    exit;
}

// ── FUNÇÕES AUXILIARES ───────────────────────────────────────

function loadQueue(): array {
    if (!file_exists(DB_FILE)) return [];
    $raw = file_get_contents(DB_FILE);
    return json_decode($raw, true) ?: [];
}

function saveQueue(array $data): void {
    file_put_contents(DB_FILE, json_encode($data, JSON_PRETTY_PRINT));
}

function fetchMPPayment($id): ?array {
    if (!$id) return null;
    $url = "https://api.mercadopago.com/v1/payments/{$id}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . MP_TOKEN,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    if (!$resp) return null;
    $data = json_decode($resp, true);
    return $data['id'] ? $data : null;
}
