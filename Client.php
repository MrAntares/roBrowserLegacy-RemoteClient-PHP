<?php

/**
 * @fileoverview Client - File Manager
 * @author Vincent Thibault (alias KeyWorld - Twitter: @robrowser)
 * @version 2.0.0
 * 
 * Changelog:
 *   v2.0.0 - Added LRU cache support for improved performance
 *   v1.5.1 - Previous version
 */


final class Client
{
	/**
	 * @var string client path
	 */
	static public $path = '';


	/**
	 * @var string data.ini file
	 */
	static public $data_ini = '';


	/**
	 * @var array grf list
	 */
	static private $grfs = array();


	/**
	 * @var bool auto extract mode
	 */
	static public $AutoExtract = false;

	/**
	 * @var array Stores the file list on the data directory.
	 */
	static public $FileList = [];

	/**
	 * @var array File index for O(1) lookups
	 * Maps normalized path => ['grfIndex' => int, 'originalPath' => string]
	 */
	static private $fileIndex = [];

	/**
	 * @var bool Whether the file index has been built
	 */
	static private $indexBuilt = false;


	/**
	 * @var LRUCache File content cache
	 */
	static private $cache = null;


	/**
	 * @var array Cache configuration
	 */
	static private $indexCacheConfig = [
		'enabled' => true,
		'dir' => 'cache/',
		'encoding' => 'CP949'
	];


	/**
	 * Initialize client file
	 *
	 * @param bool $search_data_dir Whether to index the data directory
	 * @param array $cacheConfig Cache configuration (enabled, maxFiles, maxMemoryMB)
	 * @param string $grfEncoding Encoding for filenames in GRFs (e.g. 'CP949')
	 */
	static public function init($search_data_dir, $cacheConfig = array(), $grfEncoding = 'CP949')
	{
		// Initialize LRU cache
		self::initCache($cacheConfig);

		// Initialize Index Cache Config
		self::$indexCacheConfig['encoding'] = $grfEncoding;
		if (isset($GLOBALS['CONFIGS'])) {
			self::$indexCacheConfig['enabled'] = isset($GLOBALS['CONFIGS']['INDEX_CACHE_ENABLED']) ? $GLOBALS['CONFIGS']['INDEX_CACHE_ENABLED'] : true;
			self::$indexCacheConfig['dir'] = isset($GLOBALS['CONFIGS']['INDEX_CACHE_DIR']) ? $GLOBALS['CONFIGS']['INDEX_CACHE_DIR'] : 'cache/';
		}

		// Set GRF encoding
		foreach (self::$grfs as $grf) {
			$grf->setEncoding($grfEncoding);
		}

		if ($search_data_dir) {
			$cacheFile = self::getIndexCachePath('filelist');
			$cacheKey = self::getFileListCacheKey();

			if (self::$indexCacheConfig['enabled'] && ($cached = self::loadIndexCache($cacheFile, $cacheKey))) {
				self::$FileList = $cached;
			} else {
				$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(getcwd() . '/data', FilesystemIterator::SKIP_DOTS));
				foreach ($iterator as $fi) {
					self::$FileList[] = $fi->getPathname();
				}
				if (self::$indexCacheConfig['enabled']) {
					self::saveIndexCache($cacheFile, $cacheKey, self::$FileList);
				}
			}
		}

		if (empty(self::$data_ini)) {
			Debug::write('No DATA.INI file defined in configs ?');
			return;
		}

		$path = self::$path . self::$data_ini;

		if (!file_exists($path)) {
			Debug::write('File not found: ' . $path, 'error');
			return;
		}

		if (!is_readable($path)) {
			Debug::write('Can\'t read file: ' . $path, 'error');
			return;
		}

		// Setup GRF context
		$data_ini = parse_ini_file($path, true);
		$grfs     = array();
		$info     = pathinfo($path);

		$keys     = array_keys($data_ini);
		$index    = array_search('data', array_map('strtolower', $keys));

		if ($index === false) {
			Debug::write('Can\'t find token "[Data]" in "' . $path . '".', 'error');
			return;
		}

		$grfs = $data_ini[$keys[$index]];
		ksort($grfs);

		Debug::write('File ' . $path . ' loaded.', 'success');
		Debug::write('GRFs to use :', 'info');

		// Open GRFs files
		foreach ($grfs as $index => $grf_filename) {
			Debug::write($index . ') ' . $info['dirname'] . '/' . $grf_filename);

			self::$grfs[$index] = new Grf($info['dirname'] . '/' . $grf_filename);
			self::$grfs[$index]->filename = $grf_filename;
			self::$grfs[$index]->setEncoding($grfEncoding);
		}

		if (self::$cache !== null && self::$cache->isEnabled()) {
			Debug::write('LRU Cache: Enabled', 'success');
		}

		// Build file index for O(1) lookups
		if(isset($GLOBALS['CONFIGS']['INDEX_CACHE_ENABLED']) && $GLOBALS['CONFIGS']['INDEX_CACHE_ENABLED']) {
			self::buildFileIndex();
		}
	}


	/**
	 * Build file index from all GRFs for O(1) lookups
	 * Files are indexed by normalized path (lowercase, forward slashes)
	 * Later GRFs override earlier ones (same as original behavior)
	 */
	static private function buildFileIndex()
	{
		if (self::$indexBuilt) {
			return;
		}

		$cacheFile = self::getIndexCachePath('grfindex');
		$cacheKey = self::getGrfIndexCacheKey();

		if (self::$indexCacheConfig['enabled'] && ($cached = self::loadIndexCache($cacheFile, $cacheKey))) {
			self::$fileIndex = $cached;
			self::$indexBuilt = true;
			Debug::write("File index loaded from cache: " . count(self::$fileIndex) . " unique files", 'success');
			return;
		}

		$startTime = microtime(true);
		$totalFiles = 0;

		foreach (self::$grfs as $grfIndex => $grf) {
			// Load GRF if not loaded
			if (!$grf->loaded) {
				Debug::write('Loading GRF for indexing: ' . $grf->filename, 'info');
				$grf->load();
			}

			if (!$grf->loaded) {
				continue;
			}

			// Get file list from GRF
			$files = $grf->getFileList();

			foreach ($files as $filePath) {
				// Normalize path: lowercase, forward slashes
				$normalizedPath = strtolower(str_replace('\\', '/', $filePath));

				// Later GRFs override earlier ones (higher priority)
				self::$fileIndex[$normalizedPath] = [
					'grfIndex' => $grfIndex,
					'originalPath' => $filePath
				];
				$totalFiles++;
			}
		}

		self::$indexBuilt = true;
		$elapsed = round((microtime(true) - $startTime) * 1000, 2);

		Debug::write("File index built: " . count(self::$fileIndex) . " unique files from {$totalFiles} total entries in {$elapsed}ms", 'success');

		if (self::$indexCacheConfig['enabled']) {
			self::saveIndexCache($cacheFile, $cacheKey, self::$fileIndex);
		}
	}


	/**
	 * Get path to cache file
	 * 
	 * @param string $type Cache type ('filelist' or 'grfindex')
	 * @return string File path
	 */
	static private function getIndexCachePath($type)
	{
		$dir = rtrim(self::$indexCacheConfig['dir'], '/') . '/';
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		return $dir . 'index_' . $type . '.cache';
	}


	/**
	 * Get cache key for file list
	 * 
	 * @return string Cache key
	 */
	static private function getFileListCacheKey()
	{
		$dataPath = getcwd() . '/data';
		$mtime = file_exists($dataPath) ? filemtime($dataPath) : 0;
		return md5($dataPath . '_' . $mtime);
	}


	/**
	 * Get cache key for GRF index
	 * 
	 * @return string Cache key
	 */
	static private function getGrfIndexCacheKey()
	{
		$parts = [self::$indexCacheConfig['encoding']];
		foreach (self::$grfs as $grf) {
			$parts[] = $grf->filename . ':' . (file_exists($grf->filename) ? filemtime($grf->filename) : 0);
		}
		return md5(implode('|', $parts));
	}


	/**
	 * Load index from cache file
	 * 
	 * @param string $file Cache file path
	 * @param string $key Cache key
	 * @return array|false Cached data or false
	 */
	static private function loadIndexCache($file, $key)
	{
		if (!file_exists($file)) {
			return false;
		}

		$content = file_get_contents($file);
		if ($content === false) {
			return false;
		}

		$data = unserialize($content);
		if (!is_array($data) || !isset($data['key']) || !isset($data['value']) || $data['key'] !== $key) {
			return false;
		}

		return $data['value'];
	}


	/**
	 * Save index to cache file
	 * 
	 * @param string $file Cache file path
	 * @param string $key Cache key
	 * @param array $value Data to cache
	 */
	static private function saveIndexCache($file, $key, $value)
	{
		$data = [
			'key' => $key,
			'value' => $value
		];
		file_put_contents($file, serialize($data));
	}


	/**
	 * Get file index statistics
	 * 
	 * @return array Statistics about the file index
	 */
	static public function getIndexStats()
	{
		$stats = [
			'indexBuilt' => self::$indexBuilt,
			'uniqueFiles' => count(self::$fileIndex),
			'grfCount' => count(self::$grfs),
			'grfs' => []
		];

		foreach (self::$grfs as $index => $grf) {
			$stats['grfs'][$index] = [
				'filename' => $grf->filename,
				'loaded' => $grf->loaded,
				'fileCount' => $grf->loaded ? count($grf->getFileList()) : 0
			];
		}

		return $stats;
	}

	/**
	 * Initialize LRU cache
	 *
	 * @param array $config Cache configuration
	 */
	static private function initCache($config = array())
	{
		$enabled = isset($config['enabled']) ? $config['enabled'] : true;
		$maxFiles = isset($config['maxFiles']) ? $config['maxFiles'] : 100;
		$maxMemoryMB = isset($config['maxMemoryMB']) ? $config['maxMemoryMB'] : 256;

		self::$cache = new LRUCache($maxFiles, $maxMemoryMB);
		self::$cache->setEnabled($enabled);

		if ($enabled) {
			Debug::write("Cache initialized: max {$maxFiles} files, {$maxMemoryMB}MB memory", 'info');
		} else {
			Debug::write('Cache is disabled', 'info');
		}
	}


	/**
	 * Get cache instance
	 *
	 * @return LRUCache|null
	 */
	static public function getCache()
	{
		return self::$cache;
	}


	/**
	 * Get cache statistics
	 *
	 * @return array|null
	 */
	static public function getCacheStats()
	{
		if (self::$cache === null) {
			return null;
		}
		return self::$cache->getStats();
	}



	/**
	 * Get a file from client, search it on cache, data folder, then on grf
	 *
	 * @param string $path File path
	 * @return string|false File content or false if not found
	 */
	static public function getFile($path)
	{
		$local_path         = self::$path;
		$local_path        .= str_replace('\\', '/', $path);
		$local_pathEncoded  = mb_convert_encoding($local_path, 'UTF-8');
		$grf_path           = str_replace('/', '\\', $path);
		$content = null;

		Debug::write('Searching file ' . $path . '...', 'title');

		// Check cache first (fastest path)
		if (self::$cache !== null) {
			$cached = self::$cache->get($path);
			if ($cached !== null) {
				Debug::write('File found in cache', 'success');
				return $cached;
			}
		}

		// Read from local folder (with case-insensitive resolution for case-sensitive filesystems)
		$resolvedLocalPath = self::resolveLocalPath($local_pathEncoded);
		if ($resolvedLocalPath === false && strtolower(pathinfo($local_pathEncoded, PATHINFO_EXTENSION)) === 'bmp') {
			$resolvedLocalPath = self::resolveLocalPath(preg_replace('/\.bmp$/i', '.png', $local_pathEncoded));
		}

		if ($resolvedLocalPath !== false && is_readable($resolvedLocalPath)) {
			Debug::write('File found at ' . $resolvedLocalPath, 'success');
			$content = file_get_contents($resolvedLocalPath);

			// Add to cache
			if (self::$cache !== null && $content !== false) {
				self::$cache->set($path, $content);
			}

			// Store file if auto-extract is enabled (only needed for BMP->PNG conversion of local files;
			// skipped if a .bmp request already resolved to a converted .png)
			$resolvedExt = strtolower(pathinfo($resolvedLocalPath, PATHINFO_EXTENSION));
			if (self::$AutoExtract && $resolvedExt === 'bmp') {
				$relativeResolvedPath = self::getRelativePath($resolvedLocalPath, $path);
				return self::store($relativeResolvedPath, $content);
			}

			return $content;
		} else {
			Debug::write('File not found at ' . $local_path);
		}

		// Use file index for O(1) lookup
		$normalizedPath = strtolower(str_replace('\\', '/', $path));

		if (isset(self::$fileIndex[$normalizedPath])) {
			$indexEntry = self::$fileIndex[$normalizedPath];
			$grfIndex = $indexEntry['grfIndex'];
			$originalPath = $indexEntry['originalPath'];
			$grf = self::$grfs[$grfIndex];

			Debug::write("File found in index: GRF #{$grfIndex} ({$grf->filename})", 'info');

			// Ensure GRF is loaded
			if (!$grf->loaded) {
				Debug::write('Loading GRF: ' . $grf->filename, 'info');
				$grf->load();
			}

			// Get file using original path (preserves case)
			if ($grf->getFile($originalPath, $content)) {
				if (self::$AutoExtract) {
					return self::store($path, $content);
				}
				return $content;
			}
		}

		Debug::write('File not found in index, falling back to sequential search');

		// Try path mapping for Korean filenames
		if (class_exists('PathMapping')) {
			$mappedPath = PathMapping::resolve($path);
			if ($mappedPath !== null) {
				Debug::write("Path mapping found: {$path} -> {$mappedPath}", 'info');

				// Try to find the mapped path in the index
				$normalizedMapped = strtolower(str_replace('\\', '/', $mappedPath));

				if (isset(self::$fileIndex[$normalizedMapped])) {
					$indexEntry = self::$fileIndex[$normalizedMapped];
					$grfIndex = $indexEntry['grfIndex'];
					$originalPath = $indexEntry['originalPath'];
					$grf = self::$grfs[$grfIndex];

					if (!$grf->loaded) {
						$grf->load();
					}

					if ($grf->getFile($originalPath, $content)) {
						// Cache with original requested path
						if (self::$cache !== null) {
							self::$cache->set($path, $content);
						}

						if (self::$AutoExtract) {
							return self::store($path, $content);
						}
						return $content;
					}
				}

				// Try direct GRF lookup with mapped path
				$mappedGrfPath = str_replace('/', '\\', $mappedPath);
				foreach (self::$grfs as $grf) {
					if (!$grf->loaded) {
						$grf->load();
					}

					if ($grf->getFile($mappedGrfPath, $content)) {
						if (self::$cache !== null) {
							self::$cache->set($path, $content);
						}

						if (self::$AutoExtract) {
							return self::store($path, $content);
						}
						return $content;
					}
				}
			}
		}

		// Fallback: Sequential search (for files not in index or edge cases)
		// Search in GRFs
		foreach (self::$grfs as $grf) {

			// Load GRF just if needed
			if (!$grf->loaded) {
				Debug::write('Loading GRF: ' . $grf->filename, 'info');
				$grf->load();
			}

			// If file is found
			if ($grf->getFile($grf_path, $content)) {
				// Add to cache
				if (self::$cache !== null) {
					self::$cache->set($path, $content);
				}

				if (self::$AutoExtract) {
					return self::store($path, $content);
				}

				return $content;
			}
		}

		return false;
	}


	/**
	 * Resolve a local file path case-insensitively for case-sensitive filesystems.
	 *
	 * @param string $path Local path to resolve
	 * @return string|false Resolved file path if found, or false
	 */
	static private function resolveLocalPath($path)
	{
		if (file_exists($path) && !is_dir($path)) {
			return $path;
		}

		$parsed = self::parsePathSegments($path);
		if ($parsed === false) {
			return false;
		}

		list($prefix, $segments) = $parsed;
		$current = $prefix !== '' ? $prefix : '.';

		return self::resolveLocalSegments($current, $segments, 0);
	}


	/**
	 * Recursively resolve path segments case-insensitively, trying alternate
	 * case-matching directories if an earlier match does not contain the target.
	 *
	 * @param string $current Current directory path
	 * @param array $segments Normalized path segments
	 * @param int $index Current segment index
	 * @return string|false Resolved file path or false
	 */
	static private function resolveLocalSegments($current, $segments, $index)
	{
		$segment = $segments[$index];
		$isLast = ($index === count($segments) - 1);
		$candidate = ($current === '.') ? $segment : (rtrim($current, '/') . '/' . $segment);

		if ($isLast) {
			if (file_exists($candidate) && !is_dir($candidate)) {
				return $candidate;
			}

			if (!is_dir($current) || !is_readable($current)) {
				return false;
			}

			$entries = @scandir($current);
			if ($entries === false) {
				return false;
			}

			$targetLower = self::toLower($segment);
			foreach ($entries as $entry) {
				if ($entry === '.' || $entry === '..') {
					continue;
				}
				if (self::toLower($entry) === $targetLower) {
					$entryPath = ($current === '.') ? $entry : (rtrim($current, '/') . '/' . $entry);
					if (!is_dir($entryPath)) {
						return $entryPath;
					}
				}
			}

			return false;
		}

		// Directory segment: try exact match first, then any other case-insensitive directory matches
		$candidates = [];
		$exactName = null;
		if (is_dir($candidate)) {
			$candidates[] = $candidate;
			$exactName = $segment;
		}

		if (is_dir($current) && is_readable($current)) {
			$entries = @scandir($current);
			if ($entries !== false) {
				$targetLower = self::toLower($segment);
				foreach ($entries as $entry) {
					if ($entry === '.' || $entry === '..' || $entry === $exactName) {
						continue;
					}
					if (self::toLower($entry) === $targetLower) {
						$entryPath = ($current === '.') ? $entry : (rtrim($current, '/') . '/' . $entry);
						if (is_dir($entryPath)) {
							$candidates[] = $entryPath;
						}
					}
				}
			}
		}

		foreach ($candidates as $dirCandidate) {
			$resolved = self::resolveLocalSegments($dirCandidate, $segments, $index + 1);
			if ($resolved !== false) {
				return $resolved;
			}
		}

		return false;
	}


	/**
	 * Parse a path into root prefix and normalized segments, rejecting '..' traversal.
	 *
	 * @param string $path
	 * @return array|false [prefix, segments] or false
	 */
	static private function parsePathSegments($path)
	{
		$normalized = str_replace('\\', '/', $path);
		$prefix = '';

		if (preg_match('/^[A-Za-z]:\//', $normalized, $matches)) {
			$prefix = rtrim($matches[0], '/');
			$normalized = substr($normalized, strlen($matches[0]));
		} elseif (strpos($normalized, '/') === 0) {
			$prefix = '/';
			$normalized = ltrim($normalized, '/');
		}

		$segments = array_values(array_filter(explode('/', $normalized), function ($seg) {
			return $seg !== '' && $seg !== '.';
		}));

		if (empty($segments)) {
			return false;
		}

		foreach ($segments as $seg) {
			if ($seg === '..') {
				return false;
			}
		}

		return [$prefix, $segments];
	}


	/**
	 * Lowercase helper using mb_strtolower when available.
	 *
	 * @param string $str
	 * @return string
	 */
	static private function toLower($str)
	{
		return function_exists('mb_strtolower') ? mb_strtolower($str, 'UTF-8') : strtolower($str);
	}


	/**
	 * Resolve existing parent directories case-insensitively for a local store path
	 * so auto-extraction writes into existing directories (e.g. System/ instead of system/).
	 *
	 * @param string $localPath
	 * @return string
	 */
	static private function resolveExistingParentDirs($localPath)
	{
		$parsed = self::parsePathSegments($localPath);
		if ($parsed === false) {
			return $localPath;
		}

		list($prefix, $segments) = $parsed;
		$filename = array_pop($segments);
		$current = $prefix !== '' ? $prefix : '.';

		foreach ($segments as $idx => $segment) {
			$candidate = ($current === '.') ? $segment : (rtrim($current, '/') . '/' . $segment);
			if (is_dir($candidate)) {
				$current = $candidate;
				continue;
			}

			$matched = null;
			if (is_dir($current) && is_readable($current)) {
				$entries = @scandir($current);
				if ($entries !== false) {
					$targetLower = self::toLower($segment);
					foreach ($entries as $entry) {
						if ($entry === '.' || $entry === '..') {
							continue;
						}
						if (self::toLower($entry) === $targetLower) {
							$entryPath = ($current === '.') ? $entry : (rtrim($current, '/') . '/' . $entry);
							if (is_dir($entryPath)) {
								$matched = $entryPath;
								break;
							}
						}
					}
				}
			}

			if ($matched !== null) {
				$current = $matched;
			} else {
				$remaining = array_slice($segments, $idx);
				$tail = implode('/', $remaining);
				$current = ($current === '.') ? $tail : (rtrim($current, '/') . '/' . $tail);
				break;
			}
		}

		if (empty($segments)) {
			return ($prefix !== '') ? (rtrim($prefix, '/') . '/' . $filename) : $filename;
		}

		return rtrim($current, '/') . '/' . $filename;
	}


	/**
	 * Convert a resolved local path back to an asset-relative path adjusted for resolved spelling.
	 *
	 * @param string $resolvedPath Full resolved local path
	 * @param string $requestedPath Original requested asset path
	 * @return string Asset-relative path adjusted for resolved spelling
	 */
	static private function getRelativePath($resolvedPath, $requestedPath)
	{
		$resolvedNormalized = str_replace('\\', '/', $resolvedPath);

		if (self::$path !== '') {
			$prefixNormalized = str_replace('\\', '/', self::$path);
			$trimmedPrefix = rtrim($prefixNormalized, '/') . '/';

			if (stripos($resolvedNormalized, $trimmedPrefix) === 0) {
				return substr($resolvedNormalized, strlen($trimmedPrefix));
			}

			if (stripos($resolvedNormalized, $prefixNormalized) === 0) {
				return ltrim(substr($resolvedNormalized, strlen($prefixNormalized)), '/');
			}
		}

		$assetSegments = array_values(array_filter(explode('/', str_replace('\\', '/', $requestedPath)), function ($seg) {
			return $seg !== '' && $seg !== '.';
		}));

		$resolvedSegments = array_values(array_filter(explode('/', $resolvedNormalized), function ($seg) {
			return $seg !== '' && $seg !== '.';
		}));

		$assetCount = count($assetSegments);
		if ($assetCount > 0 && count($resolvedSegments) >= $assetCount) {
			return implode('/', array_slice($resolvedSegments, -$assetCount));
		}

		return ltrim($resolvedNormalized, '/');
	}


	/**
	 * Storing file in data folder (convert it if needed)
	 *
	 * @param string $path Save to path (asset-relative path, or full/absolute path if $is_absolute is true)
	 * @param string $content File content
	 * @param bool $is_absolute Whether $path is already an absolute/full path
	 * @return string Content
	 */
	static public function store($path, $content, $is_absolute = false)
	{
		// $path         = mb_convert_encoding($path, 'UTF-8', 'ISO-8859-1'); // comment this seems to save the file in the correct folder idk why
		$current_path = $is_absolute ? '' : self::$path;
		$local_path   = self::resolveExistingParentDirs($current_path . str_replace('\\', '/', $path));
		$parent_path  = preg_replace("/[^\/]+$/", '', $local_path);
		$check_dir    = ($parent_path !== '') ? $parent_path : '.';

		if ($parent_path !== '' && !file_exists($parent_path)) {
			if (!@mkdir($parent_path, 0777, true)) {
				Debug::write("Can't build path '{$parent_path}', need write permission ?", 'error');
				return $content;
			}
		}

		if (!is_writable($check_dir)) {
			Debug::write("Can't write file to '{$check_dir}', need write permission.", 'error');
			return $content;
		}

		// storing bmp images as png
		if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'bmp') {
			$img  = imagecreatefrombmpstring($content);
			if ($img !== false && function_exists('imagepng')) {
				$path = str_ireplace('.bmp', '.png', $local_path);
				imagepng($img, $path);
				return file_get_contents($path);
			}
		}

		// Saving file
		file_put_contents($local_path, $content);
		return $content;
	}


	/**
	 * Search files in the GRF file and on the data directory.
	 *
	 * @param string $filter
	 * @return array file list
	 */
	static public function search($filter)
	{
		$out = array();

		$grf_filter = mb_convert_encoding('/' . $filter . '/i', 'UTF-8');
		foreach (self::$grfs as $grf) {

			if (!$grf->loaded) {
				$grf->load();
			}

			$list = $grf->search($grf_filter);
			$out  = array_unique(array_merge($out, $list));
		}

		$matches = array_filter(self::$FileList, function ($item) use ($filter) {
			return stripos($item, $filter) !== false;
		});

		$matches = array_map(function ($i) {
			return str_replace(getcwd(), '', $i);
		}, $matches);

		return array_unique(array_merge($out, $matches));
	}
}
