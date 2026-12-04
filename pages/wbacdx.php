<?php
# кодування UTF-8
$now = microtime(true);
version_compare(PHP_VERSION, '7.0', '>=') or die('PHP >= 7.0 required');
$host = strtolower((string)preg_replace('/:\d+$/','',(string)($_SERVER['HTTP_HOST'] ?? '')));
$heavyMode = '';
if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
	$heavyMode = 'локал';
} elseif (preg_match('/^[a-z0-9-]+\.ngrok(?:-free)?\.(?:app|dev|io)$/i', $host)) {
	$heavyMode = 'нгрок';
}

if ($heavyMode !== '') {
	set_time_limit(600);
	@ini_set('memory_limit', '512M');
	$DEADLINE = $now + 585.0;
	$MAX_TRY_TIMEOUT = 600;
} else {
	set_time_limit(30);
	$DEADLINE = $now + 13.0;
	$MAX_TRY_TIMEOUT = 12;
}

$PROTO   = 'https:/';
$WB_HOST = $PROTO . '/web.archive.org';
$W3_NS   = 'http:/' . '/www.w3.org/1999/xhtml';

function h($s) {
	return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmtBytes($bytes) {
	$b = (int)$bytes;
	if ($b < 1024) {
		return $b . ' Б';
	}
	if ($b < 1048576) {
		return round($b / 1024, 2) . ' КБ';
	}
	return round($b / 1048576, 2) . ' МБ';
}

function fmtHumanDate($ts) {
	if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})$/', $ts, $m)) {
		return "{$m[3]}.{$m[2]}.{$m[1]} {$m[4]}:{$m[5]}:{$m[6]}";
	}
	return $ts;
}

function normalizeTargetUrl($raw) {
	$u = trim((string)$raw);
	if ($u === '') {
		return '';
	}
	if (preg_match('~^https?://web\.archive\.org/web/\d+(?:[a-z_]+)?/(https?://.+)$~i', $u, $m)) {
		return $m[1];
	}
	if (!preg_match('~^https?://~i', $u)) {
		$u = 'http://' . $u;
	}
	return $u;
}

function fetchCdxRows($targetUrl) {
	global $WB_HOST, $DEADLINE, $MAX_TRY_TIMEOUT;
	$cdxUrl = $WB_HOST . '/cdx/search/cdx?url='
		. rawurlencode($targetUrl)
		. '&output=json&fl=timestamp,original,mimetype,statuscode,length,digest';

	$body = false;
	$code = 0;
	$err  = '';

	for ($try = 1; $try <= 3; $try++) {
		$rem = $DEADLINE - microtime(true);
		if ($rem < 3.0) {
			throw new RuntimeException('Перевищено безпечний ліміт часу очікування Wayback CDX API');
		}
		$reqTimeout = max(3, min($MAX_TRY_TIMEOUT, (int)floor($rem - 1.0)));


		$ch = curl_init($cdxUrl);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 5,
			CURLOPT_CONNECTTIMEOUT => min(6, $reqTimeout),
			CURLOPT_TIMEOUT        => $reqTimeout,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			CURLOPT_ENCODING       => '',
			CURLOPT_HTTPHEADER     => [
				'Accept: application/json, text/plain, */*',
				'Accept-Language: en-US,en;q=0.9',
			],
			CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0',
		]);
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err  = curl_error($ch);
		curl_close($ch);

		if ($body !== false && $code === 200 && $body !== '') {
			break;
		}
		if ($try < 3 && ($DEADLINE - microtime(true)) > 4.0) {
			usleep(350000);
		}
	}

	if ($body === false || $code >= 400 || $body === '') {
		throw new RuntimeException("CDX API помилка (HTTP $code): " . ($err ?: 'сервер тимчасово недоступний'));
	}

	$data = json_decode($body, true);
	if (!is_array($data)) {
		throw new RuntimeException('Некоректний JSON від Wayback CDX API');
	}
	if (count($data) <= 1) {
		return [];
	}

	$headers = array_shift($data);
	$rows    = [];
	foreach ($data as $item) {
		$row = [];
		foreach ($headers as $idx => $key) {
			$row[$key] = $item[$idx] ?? '';
		}
		$st = trim((string)($row['statuscode'] ?? ''));
		if ($st === '' || $st === '-' || $st === '403' || $st === '404') {
			continue;
		}
		$rows[] = $row;
	}

	return array_reverse($rows);
}

$rawInput = $_GET['url'] ?? $_POST['url'] ?? '';
if ($rawInput === '' && !empty($_SERVER['QUERY_STRING']) && strpos($_SERVER['QUERY_STRING'], '=') === false) {
	$rawInput = rawurldecode($_SERVER['QUERY_STRING']);
}
$targetUrl = normalizeTargetUrl($rawInput);
$rows      = [];
$error     = '';

if ($targetUrl !== '') {
	try {
		$rows = fetchCdxRows($targetUrl);
	} catch (Throwable $e) {
		$error = $e->getMessage();
	}
}

header('Content-Type: application/xhtml+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="utf-8"?><!DOCTYPE html>' . "\n";
echo '<html xmlns="' . $W3_NS . '" xml:lang="uk" lang="uk">' . "\n";
?>
<head>
	<meta http-equiv="X-UA-Compatible" content="IE=edge;chrome=1" />
	<meta http-equiv="Content-Type" content="application/xhtml+xml; charset=utf-8" />
	<meta name="viewport" content="initial-scale=1,width=device-width" />
	<meta name="supported-color-schemes" content="dark light" />
	<meta name="color-scheme" content="dark light" />
	<style type="text/css">
		*{box-sizing:border-box;-moz-box-sizing:border-box;-webkit-box-sizing:border-box}
		:root{--bg:#f5f5f5;--fg:#111;--lnk:#2b6cb0;--card:#fff;--brd:#ccc;--th:#e5e5e5;--even:#f9f9f9;--in:#fff;--ib:#999;--btn:#2b6cb0;--mut:#555;--eb:#fdd;--ef:#900}
		@media (prefers-color-scheme:dark){:root{--bg:#0d0d0d;--fg:#e2e8f0;--lnk:#63b3ed;--card:#141414;--brd:#2d2d2d;--th:#1f1f1f;--even:#181818;--in:#1a1a1a;--ib:#333;--btn:#2b6cb0;--mut:#888;--eb:#3b1818;--ef:#feb2b2}}
		body{margin:0;padding:0;font-family:Tahoma,Arial,sans-serif;font-size:13px;background:#f5f5f5;background:var(--bg);color:#111;color:var(--fg)}
		a{color:#2b6cb0;color:var(--lnk);text-decoration:none}
		a:hover{text-decoration:underline}
		.hero{text-align:center;padding:<?php echo $targetUrl === '' ? '11% 16px 24px' : '22px 16px 12px'; ?>}
		.search-form{width:100%;max-width:720px;margin:0 auto;display:table;table-layout:fixed}
		.search-cell-in{display:table-cell;vertical-align:middle}
		.search-cell-btn{display:table-cell;width:78px;padding-left:6px;vertical-align:middle}
		.search-input,.search-btn{display:block;width:100%;height:40px;line-height:24px;padding:7px 10px;margin:0;border:1px solid #999;font-family:Tahoma,Arial,sans-serif;font-size:14px}
		.search-input{border-color:var(--ib);background:#fff;background:var(--in);color:#111;color:var(--fg)}
		.search-btn{font-weight:bold;border-color:#2b6cb0;border-color:var(--btn);background:#2b6cb0;background:var(--btn);color:#fff;cursor:pointer;-webkit-appearance:none}
		.wrap{max-width:1180px;margin:0 auto 24px;padding:0 16px}
		.meta{margin:6px 0 10px;font-size:13px;color:#555;color:var(--mut)}
		.err{padding:10px 14px;background:#fdd;background:var(--eb);color:#900;color:var(--ef)}
		table{width:100%;border-collapse:collapse;background:#fff;background:var(--card);border:1px solid #ccc;border-color:var(--brd)}
		th,td{padding:6px 8px;border:1px solid #ccc;border-color:var(--brd);text-align:left;vertical-align:top}
		th{background:#e5e5e5;background:var(--th);white-space:nowrap}
		tr:nth-child(even) td{background:#f9f9f9;background:var(--even)}
		.num{font-family:Consolas,Monaco,monospace;white-space:nowrap}
		.src{word-break:break-all;max-width:420px}
		.foot{text-align:center;font-size:12px;color:#555;color:var(--mut);margin:14px 0 18px}
		.up{display:inline-block;margin-top:6px;font-size:14px;font-weight:bold}
	</style>
	<title><?php echo $targetUrl !== '' ? 'CDX: ' . h($targetUrl) : 'Wayback CDX'; ?></title>
</head>
<body><?php if ($heavyMode !== '') {
echo "\n\t<!-- виявлено {$heavyMode}:
	врубаємо важкий режим -->"; }
	echo "\n";
	?>	<div class="hero">
		<form class="search-form" method="get" action="">
			<div class="search-cell-in">
				<input type="text" name="url" class="search-input"
					placeholder="URL (misc.pp.ua)"
					value="<?php echo h($rawInput); ?>" />
			</div>
			<div class="search-cell-btn">
				<input type="submit" class="search-btn" value="CDX" />
			</div>
		</form>
	</div>

<?php if ($targetUrl !== ''): ?>
	<div class="wrap">
		<?php if ($error !== ''): ?>
			<div class="err"><?php echo h($error); ?></div>
		<?php elseif (!$rows): ?>
			<div class="meta">Зліпків для <strong><?php echo h($targetUrl); ?></strong> не знайдено.</div>
		<?php else: ?>
			<div class="meta">
				URL: <strong><?php echo h($targetUrl); ?></strong> · Знайдено зліпків: <strong><?php echo count($rows); ?></strong>
			</div>
			<table>
				<thead>
					<tr>
						<th>#</th>
						<th>Дата (по-людському)</th>
						<th>Timestamp (int)</th>
						<th>Unix (int)</th>
						<th>Розмір кешу</th>
						<th>HTTP</th>
						<th>MIME</th>
						<th>Source (original)</th>
						<th>Дамп</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ($rows as $i => $r):
					$ts     = (string)$r['timestamp'];
					$human  = fmtHumanDate($ts);
					$unix   = strtotime($human) ?: 0;
					$len    = (int)$r['length'];
					$orig   = (string)$r['original'];
					$wbView = $WB_HOST . '/web/' . $ts . '/' . $orig;
					$wbRaw  = $WB_HOST . '/web/' . $ts . 'id_/' . $orig;
				?>
					<tr>
						<td class="num"><?php echo $i + 1; ?></td>
						<td class="num"><a href="<?php echo h($wbView); ?>"><?php echo h($human); ?></a></td>
						<td class="num"><?php echo h($ts); ?></td>
						<td class="num"><?php echo $unix; ?></td>
						<td class="num" title="<?php echo $len; ?> байт"><?php echo h(fmtBytes($len)); ?> (<?php echo $len; ?>)</td>
						<td class="num"><?php echo h($r['statuscode']); ?></td>
						<td class="num"><?php echo h($r['mimetype']); ?></td>
						<td class="src"><?php echo h($orig); ?></td>
						<td class="num"><a href="<?php echo h($wbRaw); ?>">id_</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
<?php endif; ?>

	<div class="foot">
		<div>#<?php echo number_format(round(microtime(true) - $now, 3), 3, '.', ''); ?></div>
		<div><a href="../" title="level up" class="up">..</a></div>
	</div>
</body>
</html><?php
exit();
#EOF
