<?php

// Include library
require_once('Debug.php');
require_once('LRUCache.php');
require_once('Grf.php');
require_once('GrfDES.php');
require_once('Bmp.php');
require_once('Client.php');
require_once('Compression.php');
require_once('HttpCache.php');
require_once('MissingFilesLog.php');
require_once('HealthCheck.php');
require_once('PathMapping.php');
require_once('StartupValidator.php');
$CONFIGS = require_once('configs.php');

// Apply configs
if ($CONFIGS['DEBUG']) {
    Debug::enable();
}

// Configure compression
Compression::configure(
    $CONFIGS['COMPRESSION_ENABLED'],
    $CONFIGS['COMPRESSION_MIN_SIZE'],
    $CONFIGS['COMPRESSION_LEVEL']
);

// Configure missing files log
MissingFilesLog::configure([
    'enabled' => $CONFIGS['MISSING_LOG_ENABLED'],
    'logFile' => $CONFIGS['MISSING_LOG_FILE'],
    'maxMemoryEntries' => $CONFIGS['MISSING_LOG_MAX_ENTRIES'],
]);

// Configure path mapping for Korean filenames
PathMapping::configure([
    'enabled' => $CONFIGS['PATH_MAPPING_ENABLED'],
    'mappingFile' => $CONFIGS['PATH_MAPPING_FILE'],
]);


Client::$path        =  '';
Client::$data_ini    =  $CONFIGS['CLIENT_RESPATH'] . $CONFIGS['CLIENT_DATAINI'];
Client::$AutoExtract =  (bool)$CONFIGS['CLIENT_AUTOEXTRACT'];


// Initialize client with cache configuration
ini_set('memory_limit', $CONFIGS['MEMORY_LIMIT']);
Client::init($CONFIGS['CLIENT_ENABLESEARCH'], array(
    'enabled' => $CONFIGS['CACHE_ENABLED'],
    'maxFiles' => $CONFIGS['CACHE_MAX_FILES'],
    'maxMemoryMB' => $CONFIGS['CACHE_MAX_MEMORY_MB'],
), $CONFIGS['GRF_ENCODING']);


/**
 * API ENDPOINTS
 * Handle API requests before file serving
 */
$requestUri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
$requestPath = parse_url($requestUri, PHP_URL_PATH);

// Missing files endpoint: /api/missing-files
if (preg_match('#/api/missing-files/?$#i', $requestPath)) {
    MissingFilesLog::outputJson();
}

// Clear missing files log endpoint: /api/missing-files/clear (POST only)
if (preg_match('#/api/missing-files/clear/?$#i', $requestPath) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Access-Control-Allow-Origin: *');
    
    $success = MissingFilesLog::clearLog();
    echo json_encode([
        'success' => $success,
        'message' => $success ? 'Log cleared successfully' : 'Failed to clear log'
    ], JSON_PRETTY_PRINT);
    exit;
}

// Health check endpoint: /api/health
if (preg_match('#/api/health/?$#i', $requestPath)) {
    HealthCheck::outputJson(false);
}

// Simple health check endpoint: /api/health/simple
if (preg_match('#/api/health/simple/?$#i', $requestPath)) {
    HealthCheck::outputJson(true);
}

// Cache stats endpoint: /api/cache-stats
if (preg_match('#/api/cache-stats/?$#i', $requestPath)) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Access-Control-Allow-Origin: *');
    
    $stats = [
        'cache' => Client::getCacheStats(),
        'index' => Client::getIndexStats(),
    ];
    
    echo json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Path mapping stats endpoint: /api/path-mapping
if (preg_match('#/api/path-mapping/?$#i', $requestPath)) {
    PathMapping::outputJson();
}

// Validation endpoint: /api/validate
if (preg_match('#/api/validate/?$#i', $requestPath)) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Access-Control-Allow-Origin: *');
    
    $deepEncoding = isset($_GET['deep']) && $_GET['deep'] === 'true';
    
    $validator = new StartupValidator();
    $results = $validator->validateAll(['deepEncoding' => $deepEncoding]);
    
    http_response_code($results['success'] ? 200 : 503);
    echo json_encode($validator->getStatusJSON(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}


/**
 * SEARCH ACCESS
 * This features is only used in map/rsm/str/grf viewer
 * If you are not using them, you can comment this block
 */
if (isset($_POST['filter']) && is_string($_POST['filter'])) {
    header('Status: 200 OK', true, 200);
    header('Content-type: text/plain');

    if (!$CONFIGS['CLIENT_ENABLESEARCH']) {
        exit();
    }

    $filter = ini_get('magic_quotes_gpc') ? stripslashes($_POST['filter']) : $_POST['filter'];
    $list   = Client::search($filter);

    die( implode("\n", $list) );
}


/**
 * DIRECT ACCESS
 */
if (empty($_SERVER['REDIRECT_STATUS']) || $_SERVER['REDIRECT_STATUS'] != 404 || empty($_SERVER['REQUEST_URI'])) {
    Debug::write('Direct access, no file requested ! You have to request a file (from the url), for example: <a href="data/clientinfo.xml">data/clientinfo.xml</a>', 'error');
    Debug::output();
}


// Decode path
$path      = str_replace('\\', '/', mb_convert_encoding(urldecode($_SERVER['REQUEST_URI']),'UTF-8'));
$path      = preg_replace('/\?.*/', '', $path); // remove query
$directory = basename(dirname(__FILE__));

// Strip base URL path (e.g., '/remote' when served from a subdirectory)
$relativePath = ltrim($path, '/');
$hasScriptName = !empty($_SERVER['SCRIPT_NAME']) && strpos(str_replace('\\', '/', $_SERVER['SCRIPT_NAME']), '/') !== false;
if ($hasScriptName) {
	$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
	if ($basePath !== '' && stripos($path, $basePath . '/') === 0) {
		$relativePath = substr($path, strlen($basePath) + 1);
	}
} elseif ($directory !== '' && preg_match('#^' . preg_quote($directory, '#') . '/((?:data|BGM|System|SystemEN|AI)/|[^/]+\.(lua|lub)$)#i', $relativePath)) {
	$relativePath = substr($relativePath, strlen($directory) + 1);
}

// Reject path traversal or null bytes
if ($relativePath === '' || strpos($relativePath, "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $relativePath)) {
	Debug::write('Forbidden path.', 'error');
	Debug::output();
}

// Check Allowed directory or root-level .lua/.lub scripts
$isAllowedDir = preg_match('#^(data|BGM|System|SystemEN|AI)/#i', $relativePath);
$isRootLua    = preg_match('#^[^/]+\.(lua|lub)$#i', $relativePath);

if (!$isAllowedDir && !$isRootLua) {
	Debug::write('Forbidden directory, you can just access files located in data, BGM, System, SystemEN, AI folders or root .lua/.lub files.', 'error');
	Debug::output();
}

// Get file
$path = str_replace('/', '\\', $relativePath);
$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$file = Client::getFile($path);


// File not found, end.
if ($file === false) {
    // Log missing file
    $grf_path = str_replace('/', '\\', $path);
    MissingFilesLog::log($path, $grf_path);

    header('HTTP/1.1 404 Not Found', true, 404);
    header('Cache-Control: no-store');
    Debug::write('Failed, file not found...', 'error');
    Debug::output();
}
else {
    Debug::write('Success !', 'success');
}


// Process HTTP cache headers (ETag, Cache-Control, etc.)
// This will send 304 Not Modified if client has valid cached version
HttpCache::processCache($file, $path, $ext);


header('Status: 200 OK', true, 200);

// Set content type
header('Content-type: ' . HttpCache::getContentType($ext));

// Output
if (Debug::isEnable()) {
    Debug::output();
}

// Apply compression if appropriate (checks client support, file size, extension)
$output = Compression::compress($file, $ext);

// Set Content-Length header (important for compressed responses)
header('Content-Length: ' . strlen($output));

echo $output;