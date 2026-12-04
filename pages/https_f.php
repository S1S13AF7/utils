<?php
# Інкрементальний збирач та оновлювач S1S13AF7/https
# Нові/змінені файли отримують дату коміту (без секунд), незмінні зберігають свою дату

$now = microtime(true);
version_compare(PHP_VERSION, '7.0', '>=') or die('PHP >= 7.0 required');
class_exists('ZipArchive') or die('ZipArchive required');
set_time_limit(120);
@header('Content-Type: text/plain; charset=utf-8', true);

$PROTO     = 'https:/';
$CODE_HOST = $PROTO . '/' . implode('.', ['codeload', 'github', 'com']);
$GH_HOST   = $PROTO . '/' . implode('.', ['github', 'com']);

$OWNER = 'S1S13AF7';
$REPO  = 'https';
$REF   = 'c7a7d012876a62a5e49425dde2359a37575a23a8';

# Ігноруємо 1xx/2xx/3xx та екзотику, яку бойовий сервер не віддає як HTML-помилку
$IGNORE_CODES = [
	100,101,102,103,
	200,201,202,203,204,205,206,207,208,226,
	300,301,302,303,304,305,306,307,308,
	402,407,411,417,418,421,423,424,425,426,428,
	506,507,508,510,511
];
$IGNORE_FILES = [];
foreach ($IGNORE_CODES as $c) {
	$IGNORE_FILES["pages/HTTP{$c}.html"] = true;
}

$OUT_DIR   = __DIR__;
$SELF      = basename(__FILE__);
$ZIP_NAME  = $REPO . '.zip';
$docRoot   = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
$parentDir = dirname($OUT_DIR);
$zipDir    = ($docRoot !== '' && $OUT_DIR !== $docRoot && strpos($parentDir, $docRoot) === 0)
	? $parentDir
	: $OUT_DIR;
$ZIP_PATH  = $zipDir . DIRECTORY_SEPARATOR . $ZIP_NAME;

function httpReq($url) {
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS      => 5,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 45,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => false,
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0',
	]);
	$bin  = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err  = curl_error($ch);
	curl_close($ch);
	return [$bin, $code, $err];
}

function getRefCommitTime($ghHost, $owner, $repo, $ref, $zipMtime) {
	$url = $ghHost . "/{$owner}/{$repo}/commit/" . rawurlencode($ref);
	list($html, $code) = httpReq($url);
	if ($html !== false && $code === 200 && preg_match('/datetime="(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)"/', $html, $m)) {
		$ts = strtotime($m[1]);
		if ($ts !== false) {
			return $ts - ($ts % 60);
		}
	}
	return $zipMtime - ($zipMtime % 60);
}

$isFullSha = (bool)preg_match('/^[0-9a-f]{40}$/i', $REF);
$zipUrl    = $isFullSha
	? $CODE_HOST . "/{$OWNER}/{$REPO}/zip/{$REF}"
	: $CODE_HOST . "/{$OWNER}/{$REPO}/zip/refs/heads/{$REF}";
$tmpZip    = tempnam(sys_get_temp_dir(), 'gh_');

list($bin, $code, $err) = httpReq($zipUrl);

if ($bin === false || $code !== 200 || $bin === '') {
	@unlink($tmpZip);
	http_response_code(500);
	exit("ERROR: HTTP $code ($zipUrl): " . ($err ?: 'порожня відповідь') . "\n");
}

file_put_contents($tmpZip, $bin);

$srcZip = new ZipArchive();
if ($srcZip->open($tmpZip) !== true) {
	@unlink($tmpZip);
	http_response_code(500);
	exit("ERROR: Не вдалося відкрити отриманий ZIP-архів\n");
}

$stat0      = $srcZip->statIndex(0);
$zipTs      = isset($stat0['mtime']) && $stat0['mtime'] > 0 ? (int)$stat0['mtime'] : (int)$now;
$commitTs   = getRefCommitTime($GH_HOST, $OWNER, $REPO, $REF, $zipTs);
$downloaded = 0;
$unchanged  = 0;
$ignored    = 0;
$repoFiles  = [];
$prefix     = "{$REPO}-{$REF}/";
$prefixLen  = strlen($prefix);

for ($i = 0; $i < $srcZip->numFiles; $i++) {
	$entryName = $srcZip->getNameIndex($i);
	if (substr($entryName, -1) === '/' || strncmp($entryName, $prefix, $prefixLen) !== 0) {
		continue;
	}
	$relPath = substr($entryName, $prefixLen);
	if ($relPath === '' || $relPath === $SELF || $relPath === $ZIP_NAME) {
		continue;
	}
	if (isset($IGNORE_FILES[$relPath])) {
		$ignored++;
		continue;
	}

	$content = $srcZip->getFromIndex($i);
	if ($content === false) {
		continue;
	}

	$localPath   = $OUT_DIR . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
	$repoFiles[] = [$localPath, $relPath];

	if (is_file($localPath) && sha1_file($localPath) === sha1($content)) {
		$unchanged++;
		continue;
	}

	$dir = dirname($localPath);
	if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
		$srcZip->close();
		@unlink($tmpZip);
		http_response_code(500);
		exit("ERROR: Не вдалося створити каталог: $dir\n");
	}

	file_put_contents($localPath, $content);
	@touch($localPath, $commitTs);
	$downloaded++;
}

$srcZip->close();
@unlink($tmpZip);

$outZip = new ZipArchive();
if (!empty($repoFiles) && $outZip->open($ZIP_PATH, 
ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
	clearstatcache();
	$maxTs = 0;
	foreach ($repoFiles as $item) {
		if (is_file($item[0])) {
			$mtime = filemtime($item[0]) ?: $commitTs;
			$outZip->addFile($item[0], $item[1]);
			if (method_exists($outZip, 'setMtimeName')) {
				$outZip->setMtimeName($item[1], $mtime);
			}
			if ($mtime > $maxTs) {
				$maxTs = $mtime;
			}
		}
	}
	$outZip->close();
	if ($maxTs > 0) {
		@touch($ZIP_PATH, $maxTs);
	}
}

$shortRef = $isFullSha ? substr($REF, 0, 7) : $REF;
echo "Repo: {$OWNER}/{$REPO}@{$shortRef} (" . date('Y-m-d H:i:s', $commitTs) . ")\n";
echo "Downloaded: {$downloaded}, Unchanged: {$unchanged}, Ignored: {$ignored}\n";
echo "Packed: {$ZIP_PATH} (" . count($repoFiles) . " files)\n";

$g = number_format(round(microtime(true) - $now, 3), 3, '.', '');
exit("\n#{$g}\n");
#EOF
