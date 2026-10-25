<?php
// 純離線測試：不載入 db.php、不讀環境參數、不連資料庫。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../includes/rsvp_gate.php';

class GateStatement extends PDOStatement {
    private array|false $row;
    public function __construct(array|false $row) { $this->row = $row; }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->row; }
}
class GatePDO extends PDO {
    private array|false $row;
    public function __construct(array|false $row) { $this->row = $row; }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if ($query !== 'SELECT rsvp_enabled FROM weddings WHERE id=?') throw new RuntimeException('Unexpected query');
        return new GateStatement($this->row);
    }
}
if (($argv[1] ?? '') === '--child') {
    ob_start();
    register_shutdown_function(function () {
        $body = ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'response' => json_decode($body, true)]);
    });
    $rows = ['open' => ['rsvp_enabled' => 1], 'closed' => ['rsvp_enabled' => 0], 'missing' => false];
    rsvp_require_open(new GatePDO($rows[$argv[2]]), 1);
    echo json_encode(['ok' => true]);
    exit;
}
$passed = 0;
function check_gate(string $label, bool $ok): void {
    global $passed;
    if (!$ok) throw new RuntimeException($label);
    $passed++;
    echo "PASS {$label}\n";
}
foreach ([1,'1',true] as $value) check_gate('open value', rsvp_is_open(['rsvp_enabled' => $value]));
foreach ([0,'0',false,null,'true','',2,[],1.0] as $value) check_gate('closed or invalid value fails closed', !rsvp_is_open(['rsvp_enabled' => $value]));
check_gate('missing column fails closed', !rsvp_is_open([]));
foreach (['open','closed','missing'] as $case) {
    $proc = proc_open([PHP_BINARY, __FILE__, '--child', $case], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Unable to run child');
    $result = json_decode(stream_get_contents($pipes[1]), true);
    $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    check_gate("{$case} child exits cleanly", proc_close($proc) === 0 && $err === '');
    if ($case === 'open') {
        check_gate('open guard continues', $result['status'] === 200 && $result['response']['ok'] === true);
    } else {
        check_gate("{$case} guard rejects and requests reload", $result['status'] === 403 && $result['response']['ok'] === false && $result['response']['closed'] === true && $result['response']['reload'] === true && $result['response']['error'] === RSVP_CLOSED_MSG);
    }
}
echo "{$passed} checks passed; no database connection used.\n";
