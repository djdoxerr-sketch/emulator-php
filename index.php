<?php
// php_os_api.php
// Lightweight REST API that emulates some OS features: virtual filesystem (VFS), process table, apps list, clipboard
// Single-file demo intended for local development only (do NOT use in production without hardening)

header('Content-Type: application/json; charset=utf-8');

// CONFIG
$dataDir = __DIR__ . '/data';
@mkdir($dataDir, 0755, true);
$vfsFile = $dataDir . '/vfs.json';
$procFile = $dataDir . '/processes.json';
$clipboardFile = $dataDir . '/clipboard.txt';

// bootstrap default VFS
if (!file_exists($vfsFile)) {
    $initial = [
        '/' => [
            'type' => 'dir',
            'children' => [
                'home' => [ 'type' => 'dir', 'children' => [ 'readme.txt' => [ 'type'=>'file','content'=>'Welcome to the PHP OS API!' ] ]],
                'apps' => [ 'type' => 'dir', 'children' => [ 'terminal' => [ 'type'=>'app', 'meta'=>['cmd'=>'terminal'] ] ]],
            ],
        ],
    ];
    file_put_contents($vfsFile, json_encode($initial, JSON_PRETTY_PRINT));
}

if (!file_exists($procFile)) file_put_contents($procFile, json_encode([]));
if (!file_exists($clipboardFile)) file_put_contents($clipboardFile, '');

// Helper: load/save VFS
function load_vfs() {
    global $vfsFile;
    return json_decode(file_get_contents($vfsFile), true);
}
function save_vfs($vfs) {
    global $vfsFile;
    file_put_contents($vfsFile, json_encode($vfs, JSON_PRETTY_PRINT));
}

// Helper: simple path resolver (absolute paths only for demo)
function &resolve_path(&$vfs, $path) {
    // normalize
    $path = '/' . trim($path, '/');
    if ($path === '/') return $vfs['/'];
    $parts = array_filter(explode('/', $path));
    $node =& $vfs['/'];
    foreach ($parts as $part) {
        if (!isset($node['children'][$part])) {
            $null = null; return $null; // not found
        }
        $node =& $node['children'][$part];
    }
    return $node;
}

// Process management helpers
function load_procs() { global $procFile; return json_decode(file_get_contents($procFile), true); }
function save_procs($procs) { global $procFile; file_put_contents($procFile, json_encode($procs, JSON_PRETTY_PRINT)); }
function spawn_process($name, $meta = []) {
    $procs = load_procs();
    $pid = time() . rand(100,999);
    $procs[$pid] = ['pid'=>$pid, 'name'=>$name, 'meta'=>$meta, 'started'=>date(DATE_ISO8601)];
    save_procs($procs);
    return $procs[$pid];
}

// Simple router
$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$segments = array_values(array_filter(explode('/', $uri)));

// For convenience: /api/...
if (count($segments) === 0 || $segments[0] !== 'api') {
    echo json_encode(['ok'=>false,'error'=>'This file is intended to serve /api endpoints.']); exit;
}

$resource = $segments[1] ?? null;
$action = $segments[2] ?? null;

try {
    switch ($resource) {
        case 'fs':
            handle_fs($action, $method);
            break;
        case 'apps':
            handle_apps($action, $method);
            break;
        case 'processes':
            handle_processes($action, $method);
            break;
        case 'clipboard':
            handle_clipboard($action, $method);
            break;
        case 'exec':
            handle_exec($action, $method);
            break;
        default:
            http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Unknown resource']);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
}

// ---------- Handlers ----------
function handle_fs($action, $method) {
    switch ($action) {
        case 'list':
            $path = $_GET['path'] ?? '/';
            $vfs = load_vfs();
            $node =& resolve_path($vfs, $path);
            if (!$node) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Path not found']); return; }
            if ($node['type'] !== 'dir') { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Not a directory']); return; }
            echo json_encode(['ok'=>true,'path'=>$path,'children'=>array_keys($node['children'])]);
            break;
        case 'read':
            $path = $_GET['path'] ?? null;
            if (!$path) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing path']); return; }
            $vfs = load_vfs();
            $node =& resolve_path($vfs, $path);
            if (!$node) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Path not found']); return; }
            if ($node['type'] !== 'file') { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Not a file']); return; }
            echo json_encode(['ok'=>true,'path'=>$path,'content'=>$node['content']]);
            break;
        case 'write':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $path = $body['path'] ?? null; $content = $body['content'] ?? '';
            if (!$path) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing path']); return; }
            $vfs = load_vfs();
            // find parent
            $parentPath = rtrim(dirname($path), '\\'); if ($parentPath === '') $parentPath = '/';
            $name = basename($path);
            $parent =& resolve_path($vfs, $parentPath);
            if (!$parent || $parent['type'] !== 'dir') { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Parent not found']); return; }
            $parent['children'][$name] = ['type'=>'file','content'=>$content];
            save_vfs($vfs);
            echo json_encode(['ok'=>true,'path'=>$path]);
            break;
        case 'mkdir':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $path = $body['path'] ?? null;
            if (!$path) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing path']); return; }
            $vfs = load_vfs();
            $parentPath = rtrim(dirname($path), '\\'); if ($parentPath === '') $parentPath = '/';
            $name = basename($path);
            $parent =& resolve_path($vfs, $parentPath);
            if (!$parent || $parent['type'] !== 'dir') { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Parent not found']); return; }
            $parent['children'][$name] = ['type'=>'dir','children'=>[]];
            save_vfs($vfs);
            echo json_encode(['ok'=>true,'path'=>$path]);
            break;
        case 'delete':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $path = $body['path'] ?? null;
            if (!$path) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing path']); return; }
            $vfs = load_vfs();
            $parentPath = rtrim(dirname($path), '\\'); if ($parentPath === '') $parentPath = '/';
            $name = basename($path);
            $parent =& resolve_path($vfs, $parentPath);
            if (!$parent || $parent['type'] !== 'dir' || !isset($parent['children'][$name])) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Not found']); return; }
            unset($parent['children'][$name]);
            save_vfs($vfs);
            echo json_encode(['ok'=>true]);
            break;
        default:
            http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Unknown fs action']);
    }
}

function handle_apps($action, $method) {
    switch ($action) {
        case 'list':
            // scan /apps
            $vfs = load_vfs();
            $appsNode =& resolve_path($vfs, '/apps');
            $apps = [];
            if ($appsNode && isset($appsNode['children'])) {
                foreach ($appsNode['children'] as $k=>$v) $apps[] = ['id'=>$k,'meta'=>$v['meta']??[],'type'=>$v['type']];
            }
            echo json_encode(['ok'=>true,'apps'=>$apps]);
            break;
        case 'launch':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $appId = $body['app'] ?? null; if (!$appId) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing app id']); return; }
            // simplistic: spawn a process entry and return PID
            $proc = spawn_process('app:' . $appId, ['app'=>$appId]);
            echo json_encode(['ok'=>true,'process'=>$proc]);
            break;
        default:
            http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Unknown apps action']);
    }
}

function handle_processes($action, $method) {
    switch ($action) {
        case 'list':
            $procs = load_procs(); echo json_encode(['ok'=>true,'processes'=>array_values($procs)]); break;
        case 'kill':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $pid = $body['pid'] ?? null; if (!$pid) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing pid']); return; }
            $procs = load_procs();
            if (!isset($procs[$pid])) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'PID not found']); return; }
            unset($procs[$pid]); save_procs($procs); echo json_encode(['ok'=>true]); break;
        default:
            http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Unknown processes action']);
    }
}

function handle_clipboard($action, $method) {
    global $clipboardFile;
    switch ($method) {
        case 'GET':
            echo json_encode(['ok'=>true,'text'=>file_get_contents($clipboardFile)]); break;
        case 'POST':
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $text = $body['text'] ?? '';
            file_put_contents($clipboardFile, $text);
            echo json_encode(['ok'=>true]); break;
        default:
            http_response_code(405); echo json_encode(['ok'=>false,'error'=>'Method not allowed']);
    }
}

function handle_exec($action, $method) {
    // For security reasons this endpoint DOES NOT run arbitrary shell commands.
    // It's a simulated command executor for a small set of safe commands.
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $cmd = $body['cmd'] ?? null; if (!$cmd) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing cmd']); return; }
    switch ($cmd) {
        case 'ls':
            $path = $body['path'] ?? '/';
            $vfs = load_vfs(); $node =& resolve_path($vfs, $path);
            if (!$node) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Not found']); return; }
            if ($node['type'] !== 'dir') { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Not a dir']); return; }
            echo json_encode(['ok'=>true,'out'=>array_keys($node['children'])]);
            break;
        case 'cat':
            $path = $body['path'] ?? null; if (!$path) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Missing path']); return; }
            $vfs = load_vfs(); $node =& resolve_path($vfs, $path);
            if (!$node || $node['type']!=='file') { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'File not found']); return; }
            echo json_encode(['ok'=>true,'out'=>$node['content']]);
            break;
        default:
            http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Unknown or forbidden command']);
    }
}

// ---------- End of file ----------

?>
