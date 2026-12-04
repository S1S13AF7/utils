<?php
# кодування UTF-8
#@header('Content-Type: text/plain; charset=utf-8', true); # без хедера як html

$tz = in_array('Europe/Kyiv',timezone_identifiers_list(), true)?'Kyiv':'Kiev';
$tz = "Europe/{$tz}";

if (function_exists('date_default_timezone_set')) {
	@date_default_timezone_set($tz);
} elseif (function_exists('ini_set')) {
	@ini_set('date.timezone', $tz);
} else {
	$tz = false;
}

$time = (isset($_GET['time'])) ? (int) $_GET['time'] : time();
$text = date('d.m.Y H:i:s', $time);
$info = $tz ? " ['{$tz}']" : '';

exit("UNIXTIME: {$time} = {$text}{$info}");
#EOF
