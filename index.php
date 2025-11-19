<?php
class GitHubStars {
	private $owner;
	private $repo;
	private $token;
	private $userAgent;
	private $config;
	private $cacheDir;
	private $cacheFile;
	private $lockFile;
	private $cacheTtl = 3600;

	public function __construct() {
		// 解析 repos 参数，支持三种形式
		$param = trim($_GET['repos'] ?? '');
		$param = preg_replace('#^https?://#i', '', $param);
		$param = preg_replace('#^github\.com/#i', '', $param);
		$parts = explode('/', $param);
		$this->owner = $parts[0] ?? '';
		$this->repo = $parts[1] ?? '';

		$this->token = $_GET['token'] ?? null;
		$this->userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0';
		$this->config = ['timeout' => 10];

		$this->cacheDir = __DIR__ . '/cache_github';
		$cacheKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', "{$this->owner}_{$this->repo}");
		$this->cacheFile = "$this->cacheDir/$cacheKey.json";
		$this->lockFile = "$this->cacheDir/$cacheKey.lock";

		is_dir($this->cacheDir) || mkdir($this->cacheDir, 0755, true);
	}

	private function httpRequest($url) {
		$headers = [
			'Accept: application/vnd.github.v3.star+json',
			'User-Agent: ' . $this->userAgent,
			'Origin: https://www.star-history.com',
			'Referer: https://www.star-history.com/',
		];
		if ($this->token) $headers[] = 'Authorization: token ' . $this->token;

		// 优先 curl
		if (function_exists('curl_init')) {
			$ch = curl_init($url);
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPPROXYTUNNEL => true,
				CURLOPT_SSL_VERIFYPEER => false,
				CURLOPT_TIMEOUT => $this->config['timeout'],
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_HEADER => true,
			]);
			if (isset($this->config['proxy']) && $this->config['proxy']) curl_setopt($ch, CURLOPT_PROXY, $this->config['proxy']);
			
			$resp = curl_exec($ch);
			$err  = curl_error($ch);
			$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$hdr  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
			curl_close($ch);
			return [$resp, $err, $code, $hdr];
		}

		// 回退 file_get_contents
		if (ini_get('allow_url_fopen')) {
			$context = stream_context_create([
				'http' => [
					'method' => 'GET',
					'header' => implode("\r\n", $headers),
					'timeout' => $this->config['timeout'],
				]
			]);
			$resp = @file_get_contents($url, false, $context);
			$hdr  = 0;
			$code = isset($http_response_header[0]) && preg_match('#\s(\d{3})#', $http_response_header[0], $m) ? (int)$m[1] : 200;
			return [$resp, null, $code, $hdr];
		}

		return [null, '服务器不支持 curl 或 allow_url_fopen', 500, 0];
	}

	private function fetchPage($page, $attempt = 0) {
		$url = "https://api.github.com/repos/{$this->owner}/{$this->repo}/stargazers?per_page=100&page=$page";
		[$resp, $err, $code, $hdr] = $this->httpRequest($url);

		if (($err || $code !== 200) && $attempt < 2) {
			sleep(1);
			return $this->fetchPage($page, $attempt + 1);
		}
		if ($err || $code !== 200) return ['error' => $err ?: "HTTP $code", 'status' => $code];

		$headers = substr($resp, 0, $hdr);
		$body    = $hdr ? substr($resp, $hdr) : $resp;
		$data    = json_decode($body, true);
		return json_last_error() === JSON_ERROR_NONE ? ['data' => $data, 'headers' => $headers] : ['error' => 'JSON 解析错误', 'status' => 500];
	}

	private function fetchPages(array $pages) {
		// 并发检测
		if (function_exists('curl_multi_init') && function_exists('curl_multi_exec')) {
			$mh = @curl_multi_init();
			if ($mh) {
				$handles = [];
				foreach ($pages as $p) {
					$url = "https://api.github.com/repos/{$this->owner}/{$this->repo}/stargazers?per_page=100&page=$p";
					$ch  = curl_init($url);
					curl_setopt_array($ch, [
						CURLOPT_RETURNTRANSFER => true,
						CURLOPT_HTTPPROXYTUNNEL => true,
						CURLOPT_SSL_VERIFYPEER => false,
						CURLOPT_TIMEOUT => $this->config['timeout'],
						CURLOPT_HTTPHEADER => [
							'Accept: application/vnd.github.v3.star+json',
							'User-Agent: ' . $this->userAgent,
							$this->token ? 'Authorization: token ' . $this->token : '',
						],
						CURLOPT_HEADER => true,
					]);
					if (isset($this->config['proxy']) && $this->config['proxy']) curl_setopt($ch, CURLOPT_PROXY, $this->config['proxy']);
					curl_multi_add_handle($mh, $ch);
					$handles[$p] = $ch;
				}
				do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.1); } while ($running > 0);
				$all = [];
				foreach ($handles as $ch) {
					$resp = curl_multi_getcontent($ch);
					$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
					$hdr  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
					$body = substr($resp, $hdr);
					if ($code === 200 && ($json = json_decode($body, true)) && json_last_error() === JSON_ERROR_NONE) {
						$all = array_merge($all, $json);
					}
					curl_multi_remove_handle($mh, $ch);
					curl_close($ch);
				}
				curl_multi_close($mh);
				return $all;
			}
		}
		// 回退逐页
		$all = [];
		foreach ($pages as $p) {
			$res = $this->fetchPage($p);
			if (isset($res['data'])) $all = array_merge($all, $res['data']);
		}
		return $all;
	}

	public function run() {
		$lockFp = fopen($this->lockFile, 'c') or $this->exitError('无法打开锁文件');
		flock($lockFp, LOCK_EX);

		if (file_exists($this->cacheFile) && time() - filemtime($this->cacheFile) < $this->cacheTtl) {
			$this->returnCache(file_get_contents($this->cacheFile), $lockFp);
		}

		if (empty($this->token)) $this->exitError('需要 Github Token', 403, $lockFp);

		$first = $this->fetchPage(1);
		if (isset($first['error'])) $this->exitError($first['error'], $first['status'] ?? 500, $lockFp);

		$allStars   = $first['data'];
		$headers    = $first['headers'];
		$totalPages = preg_match('/<[^>]+page=(\d+)>;\s*rel="last"/', $headers, $m) ? (int)$m[1] : 1;

		if ($totalPages > 1) {
			$pages = range(2, $totalPages);
			foreach (array_chunk($pages, 30) as $batch) {
				$allStars = array_merge($allStars, $this->fetchPages($batch));
			}
		}

		usort($allStars, fn($a, $b) => strcmp($a['starred_at'], $b['starred_at']));
		$json = json_encode($allStars);
		file_put_contents($this->cacheFile, $json);

		$this->returnCache($json, $lockFp);
	}

	private function exitError($msg, $code = 500, $lockFp = null) {
		http_response_code($code);
		header('Content-Type: application/json');
		echo json_encode(['error' => $code === 403 ? '需要 Github Token' : $msg]);
		if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
		exit;
	}

	private function returnCache($data, $lockFp) {
		header('Content-Type: application/json');
		header("Cache-Control: public, max-age={$this->cacheTtl}");
		header('Vary: Accept');
		header('Expires: ' . gmdate('D, d M Y H:i:s \G\M\T', time() + $this->cacheTtl));
		echo $data;
		flock($lockFp, LOCK_UN);
		fclose($lockFp);
		exit;
	}
}

if (($_GET['action'] ?? '') === 'get_stars_list' && isset($_GET['repos'])) {
	(new GitHubStars())->run();
}
?>
<!DOCTYPE html>
<html lang="zh">

<head>
	<meta charset="utf-8"/>
	<meta http-equiv="X-UA-Compatible" content="IE=edge"/>
	<meta name="theme-color" content="#000000"/>
	<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
	<link rel="apple-touch-icon-precomposed" sizes="144x144" href="data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz4KPHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB2aWV3Qm94PSIwIDAgNTEyIDUxMiI+CiAgPGRlZnM+CiAgICA8cGF0aCBpZD0icmV1c2UtMCIgZD0ibTUwNy4xNDEgODcuNDQ0IDc1LjQ2NSAxNTguMTQ5IDE3My43MjggMjIuOS0xMjcuMDg4IDEyMC42NDIgMzEuOTA1IDE3Mi4zMDItMTU0LjAxLTgzLjU4OC0xNTQuMDEgODMuNTg4IDMxLjkwNS0xNzIuMzAyLTEyNy4wODgtMTIwLjY0MiAxNzMuNzI4LTIyLjlaIiAvPgogIDwvZGVmcz4KICA8c3R5bGU+CiAgICAjc3RhciB7IGZpbGw6IzZjNjNmZiB9CiAgICAjY2hhcnQtbGluZSB7CiAgICAgIHN0cm9rZS1saW5lam9pbjpyb3VuZDsKICAgICAgc3Ryb2tlLXdpZHRoOjcwcHg7CiAgICAgIGZpbGw6bm9uZTsKICAgICAgY2xpcC1wYXRoOnVybCgjY2xpcC0wKTsKICAgICAgc3Ryb2tlOiNmZmYKICAgIH0KCiAgICBAbWVkaWEgKHByZWZlcnMtY29sb3Itc2NoZW1lOiBkYXJrKSB7CiAgICAgICNzdGFyIHsgZmlsbDojZmZmIH0KICAgICAgI2NoYXJ0LWxpbmUgeyBzdHJva2U6IzZjNjNmZiB9CiAgICB9CiAgPC9zdHlsZT4KICA8ZGVmcz4KICAgIDxjbGlwUGF0aCBpZD0iY2xpcC0wIj4KICAgICAgPHVzZSB4bGluazpocmVmPSIjcmV1c2UtMCIgdHJhbnNmb3JtPSJyb3RhdGUoMTI1Ljk5OTk4IDQxMC43MjYyNTY3NyAyMzkuODQzNzIwNykiLz4KICAgIDwvY2xpcFBhdGg+CiAgPC9kZWZzPgogIDx1c2UgaWQ9InN0YXIiIHhsaW5rOmhyZWY9IiNyZXVzZS0wIiB0cmFuc2Zvcm09InJvdGF0ZSgxMjUuOTk5OTg4IDQxMC43MjYxNzAzNyAyMzkuODQzNzExMzkpIHNjYWxlKC45OTk5OTk4NikiLz4KICA8cGF0aCBpZD0iY2hhcnQtbGluZSIgZD0ibTQyLjY0OCA1MDYuMjExIDE1NS40MTMtMzEwLjc4OSAxMDUuMDMzIDE3OC4wOUw0MjkuNjI2LTMuMDciIC8+Cjwvc3ZnPg=="/>
	<link rel="apple-touch-icon-precomposed" sizes="152x152" href="data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz4KPHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB2aWV3Qm94PSIwIDAgNTEyIDUxMiI+CiAgPGRlZnM+CiAgICA8cGF0aCBpZD0icmV1c2UtMCIgZD0ibTUwNy4xNDEgODcuNDQ0IDc1LjQ2NSAxNTguMTQ5IDE3My43MjggMjIuOS0xMjcuMDg4IDEyMC42NDIgMzEuOTA1IDE3Mi4zMDItMTU0LjAxLTgzLjU4OC0xNTQuMDEgODMuNTg4IDMxLjkwNS0xNzIuMzAyLTEyNy4wODgtMTIwLjY0MiAxNzMuNzI4LTIyLjlaIiAvPgogIDwvZGVmcz4KICA8c3R5bGU+CiAgICAjc3RhciB7IGZpbGw6IzZjNjNmZiB9CiAgICAjY2hhcnQtbGluZSB7CiAgICAgIHN0cm9rZS1saW5lam9pbjpyb3VuZDsKICAgICAgc3Ryb2tlLXdpZHRoOjcwcHg7CiAgICAgIGZpbGw6bm9uZTsKICAgICAgY2xpcC1wYXRoOnVybCgjY2xpcC0wKTsKICAgICAgc3Ryb2tlOiNmZmYKICAgIH0KCiAgICBAbWVkaWEgKHByZWZlcnMtY29sb3Itc2NoZW1lOiBkYXJrKSB7CiAgICAgICNzdGFyIHsgZmlsbDojZmZmIH0KICAgICAgI2NoYXJ0LWxpbmUgeyBzdHJva2U6IzZjNjNmZiB9CiAgICB9CiAgPC9zdHlsZT4KICA8ZGVmcz4KICAgIDxjbGlwUGF0aCBpZD0iY2xpcC0wIj4KICAgICAgPHVzZSB4bGluazpocmVmPSIjcmV1c2UtMCIgdHJhbnNmb3JtPSJyb3RhdGUoMTI1Ljk5OTk4IDQxMC43MjYyNTY3NyAyMzkuODQzNzIwNykiLz4KICAgIDwvY2xpcFBhdGg+CiAgPC9kZWZzPgogIDx1c2UgaWQ9InN0YXIiIHhsaW5rOmhyZWY9IiNyZXVzZS0wIiB0cmFuc2Zvcm09InJvdGF0ZSgxMjUuOTk5OTg4IDQxMC43MjYxNzAzNyAyMzkuODQzNzExMzkpIHNjYWxlKC45OTk5OTk4NikiLz4KICA8cGF0aCBpZD0iY2hhcnQtbGluZSIgZD0ibTQyLjY0OCA1MDYuMjExIDE1NS40MTMtMzEwLjc4OSAxMDUuMDMzIDE3OC4wOUw0MjkuNjI2LTMuMDciIC8+Cjwvc3ZnPg=="/>
	<link rel="icon" type="image/png" href="data:image/png;base64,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" sizes="32x32"/>
	<link rel="icon" type="image/png" href="data:image/png;base64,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" sizes="16x16"/>
	<link rel="icon" type="image/svg" href="data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz4KPHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB2aWV3Qm94PSIwIDAgNTEyIDUxMiI+CiAgPGRlZnM+CiAgICA8cGF0aCBpZD0icmV1c2UtMCIgZD0ibTUwNy4xNDEgODcuNDQ0IDc1LjQ2NSAxNTguMTQ5IDE3My43MjggMjIuOS0xMjcuMDg4IDEyMC42NDIgMzEuOTA1IDE3Mi4zMDItMTU0LjAxLTgzLjU4OC0xNTQuMDEgODMuNTg4IDMxLjkwNS0xNzIuMzAyLTEyNy4wODgtMTIwLjY0MiAxNzMuNzI4LTIyLjlaIiAvPgogIDwvZGVmcz4KICA8c3R5bGU+CiAgICAjc3RhciB7IGZpbGw6IzZjNjNmZiB9CiAgICAjY2hhcnQtbGluZSB7CiAgICAgIHN0cm9rZS1saW5lam9pbjpyb3VuZDsKICAgICAgc3Ryb2tlLXdpZHRoOjcwcHg7CiAgICAgIGZpbGw6bm9uZTsKICAgICAgY2xpcC1wYXRoOnVybCgjY2xpcC0wKTsKICAgICAgc3Ryb2tlOiNmZmYKICAgIH0KCiAgICBAbWVkaWEgKHByZWZlcnMtY29sb3Itc2NoZW1lOiBkYXJrKSB7CiAgICAgICNzdGFyIHsgZmlsbDojZmZmIH0KICAgICAgI2NoYXJ0LWxpbmUgeyBzdHJva2U6IzZjNjNmZiB9CiAgICB9CiAgPC9zdHlsZT4KICA8ZGVmcz4KICAgIDxjbGlwUGF0aCBpZD0iY2xpcC0wIj4KICAgICAgPHVzZSB4bGluazpocmVmPSIjcmV1c2UtMCIgdHJhbnNmb3JtPSJyb3RhdGUoMTI1Ljk5OTk4IDQxMC43MjYyNTY3NyAyMzkuODQzNzIwNykiLz4KICAgIDwvY2xpcFBhdGg+CiAgPC9kZWZzPgogIDx1c2UgaWQ9InN0YXIiIHhsaW5rOmhyZWY9IiNyZXVzZS0wIiB0cmFuc2Zvcm09InJvdGF0ZSgxMjUuOTk5OTg4IDQxMC43MjYxNzAzNyAyMzkuODQzNzExMzkpIHNjYWxlKC45OTk5OTk4NikiLz4KICA8cGF0aCBpZD0iY2hhcnQtbGluZSIgZD0ibTQyLjY0OCA1MDYuMjExIDE1NS40MTMtMzEwLjc4OSAxMDUuMDMzIDE3OC4wOUw0MjkuNjI2LTMuMDciIC8+Cjwvc3ZnPg==" sizes="32x32"/>
	<link rel="icon" type="image/svg" href="data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz4KPHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB2aWV3Qm94PSIwIDAgNTEyIDUxMiI+CiAgPGRlZnM+CiAgICA8cGF0aCBpZD0icmV1c2UtMCIgZD0ibTUwNy4xNDEgODcuNDQ0IDc1LjQ2NSAxNTguMTQ5IDE3My43MjggMjIuOS0xMjcuMDg4IDEyMC42NDIgMzEuOTA1IDE3Mi4zMDItMTU0LjAxLTgzLjU4OC0xNTQuMDEgODMuNTg4IDMxLjkwNS0xNzIuMzAyLTEyNy4wODgtMTIwLjY0MiAxNzMuNzI4LTIyLjlaIiAvPgogIDwvZGVmcz4KICA8c3R5bGU+CiAgICAjc3RhciB7IGZpbGw6IzZjNjNmZiB9CiAgICAjY2hhcnQtbGluZSB7CiAgICAgIHN0cm9rZS1saW5lam9pbjpyb3VuZDsKICAgICAgc3Ryb2tlLXdpZHRoOjcwcHg7CiAgICAgIGZpbGw6bm9uZTsKICAgICAgY2xpcC1wYXRoOnVybCgjY2xpcC0wKTsKICAgICAgc3Ryb2tlOiNmZmYKICAgIH0KCiAgICBAbWVkaWEgKHByZWZlcnMtY29sb3Itc2NoZW1lOiBkYXJrKSB7CiAgICAgICNzdGFyIHsgZmlsbDojZmZmIH0KICAgICAgI2NoYXJ0LWxpbmUgeyBzdHJva2U6IzZjNjNmZiB9CiAgICB9CiAgPC9zdHlsZT4KICA8ZGVmcz4KICAgIDxjbGlwUGF0aCBpZD0iY2xpcC0wIj4KICAgICAgPHVzZSB4bGluazpocmVmPSIjcmV1c2UtMCIgdHJhbnNmb3JtPSJyb3RhdGUoMTI1Ljk5OTk4IDQxMC43MjYyNTY3NyAyMzkuODQzNzIwNykiLz4KICAgIDwvY2xpcFBhdGg+CiAgPC9kZWZzPgogIDx1c2UgaWQ9InN0YXIiIHhsaW5rOmhyZWY9IiNyZXVzZS0wIiB0cmFuc2Zvcm09InJvdGF0ZSgxMjUuOTk5OTg4IDQxMC43MjYxNzAzNyAyMzkuODQzNzExMzkpIHNjYWxlKC45OTk5OTk4NikiLz4KICA8cGF0aCBpZD0iY2hhcnQtbGluZSIgZD0ibTQyLjY0OCA1MDYuMjExIDE1NS40MTMtMzEwLjc4OSAxMDUuMDMzIDE3OC4wOUw0MjkuNjI2LTMuMDciIC8+Cjwvc3ZnPg==" sizes="16x16"/>
	<title>GitHub Stellar</title>
	<meta name="description" content="星标数据分析工具"/>
	<meta name="author" content="https://github.com/hmjz100"/>

	<script src="https://unpkg.com/chart.js@4.5.0/dist/chart.umd.min.js"></script>
	<script src="https://unpkg.com/jquery@3.7.1/dist/jquery.min.js"></script>
	<script src="https://unpkg.com/jquery-lazyload@1.9.7/jquery.lazyload.js"></script>
	<style>
		html:has(body.centered) {
			height: 100%;
			width: 100%;
		}

		html,
		body {
			margin: 0;
			padding: 0;
		}

		body {
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: flex-start;
			font-family: Arial, sans-serif;
			background-color: #f4f4f9;
			color: #333;
			transition: background-color 0.3s, color 0.3s, justify-content 0.3s;
			gap: 30px;
			margin: 3%;
		}

		/* 初始居中状态 */
		body.centered {
			height: 100%;
			margin: 0;
			justify-content: center;
		}

		body.dark {
			background-color: #0d1117;
			color: #e4e4f0;
		}

		a {
			color: #574AB8;
			transition: color 0.3s, opacity 0.3s;
			text-decoration: none;
		}

		a:hover {
			opacity: .8;
		}

		.header, .footer {
			display: flex;
			flex-direction: column;
			align-items: center;
		}

		.header #title {
			font-size: 2em;
			font-weight: bold;
			color: #574AB8;
		}

		.header #description {
			font-size: 1.3em;
		}


		body.dark .header #title {
			color: #9e86ff;
		}

		.controls {
			display: flex;
			flex-wrap: wrap; /* 允许在小屏幕换行 */
			gap: 10px;
			justify-content: center;
			align-items: center; /* 垂直居中对齐 */
		}

		.controls input[type="text"],
		.controls input[type="password"],
		.controls button {
			padding: 10px 14px;
			border: 2px solid #574AB8;
			border-radius: 8px;
			font-size: 16px;
			transition: background-color 0.3s, color 0.3s, opacity 0.3s;
		}

		.controls input[type="text"],
		.controls input[type="password"] {
			background-color: #fff;
			color: #333;
		}

		/* 隐藏零值复选框容器样式 */
		.checkbox-container {
			display: flex;
			align-items: center;
			padding: 10px;
			border: 2px solid #574AB8;
			border-radius: 8px;
			background-color: #fff;
			height: 18px; /* 与按钮/输入框高度对齐 */
		}

		.checkbox-container label {
			font-size: 16px;
			margin-left: 5px;
			user-select: none;
		}

		.checkbox-container input[type="checkbox"] {
			/* 重置默认样式以适配容器 */
			margin: 0;
			padding: 0;
			border: none;
			width: auto;
			height: auto;
		}

		body.dark .controls input[type="text"],
		body.dark .controls input[type="password"],
		body.dark .checkbox-container {
			background-color: #212830;
			color: #e4e4f0;
		}

		body.dark .checkbox-container {
			color: #e4e4f0;
		}

		.controls button {
			background-color: #574AB8;
			color: #fff;
			cursor: pointer;
		}

		.controls button:hover {
			opacity: .8;
		}

		/* Loader 动画 */
		#loader {
			display: none;
			border: 8px solid #574AB833;
			border-top: 8px solid #574AB8;
			border-radius: 50%;
			width: 60px;
			height: 60px;
			animation: spin 1s linear infinite;
			margin-top: 20px;
		}

		@keyframes spin {
			from {
				transform: rotate(0deg);
			}

			to {
				transform: rotate(360deg);
			}
		}

		/* 图表容器：负责外观（背景、阴影）和滚动区域 */
		.chart-container {
			display: none;
			position: relative;
			width: 100%;
			background-color: #fff;
			border-radius: 12px;
			box-shadow: 0 0 15px #574AB833;
			transition: background-color 0.3s, box-shadow 0.3s;

			/* 关键：允许横向滚动 */
			overflow-x: auto;
			overflow-y: hidden;
		}

		/* 自定义滚动条样式 (Webkit) */
		.chart-container::-webkit-scrollbar {
			height: 8px;
		}
		.chart-container::-webkit-scrollbar-track {
			background: transparent;
		}
		.chart-container::-webkit-scrollbar-thumb {
			background-color: #574AB866;
			border-radius: 4px;
		}
		body.dark .chart-container::-webkit-scrollbar-thumb {
			background-color: #9e86ff66;
		}

		body.dark .chart-container {
			background-color: #212830;
			box-shadow: 0 0 15px #574AB833;
		}

		/* 内部盒子：负责撑开宽度 */
		.chart-box {
			height: 400px; /* 图表实际高度 */
			width: 100%;   /* 默认100%，JS会动态修改这里 */
			position: relative;
		}

		.grid-container {
			width: 100%;
			display: grid;
			grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
			gap: 20px;
		}

		.stargazer-item {
			display: flex;
			align-items: center;
			padding: 12px;
			background-color: #fff;
			border-radius: 8px;
			box-shadow: 0 0 15px #574AB833;
			transition: background-color 0.3s, box-shadow 0.3s, opacity 0.3s;
			text-decoration: none;
		}

		.stargazer-item:hover {
			opacity: .8;
		}

		body.dark .stargazer-item {
			background-color: #212830;
			box-shadow: 0 0 15px #574AB833;
		}

		.stargazer-item img.avatar {
			width: 40px;
			height: 40px;
			border-radius: 10%;
		}

		.stargazer-item .info {
			margin-left: 12px;
			display: flex;
			flex-direction: column;
			font-size: 14px;
		}

		.stargazer-item .info .login {
			font-weight: bold;
			color: #574AB8;
			font-size: 16px;
		}

		body.dark .stargazer-item .info .login {
			color: #9e86ff;
		}

		.stargazer-item .info .time {
			margin-top: 4px;
			display: flex;
			align-items: center;
			color: #666;
			font-size: 16px;
		}

		body.dark .stargazer-item .info .time {
			color: #ccc;
		}

		.stargazer-item .info .time .icon {
			margin-right: 4px;
			font-style: normal;
		}
	</style>
</head>

<body class="centered">
	<div class="header">
		<div id="title">GitHub Stellar</div>
		<div id="description">星标数据分析工具</div>
	</div>

	<div class="controls">
		<input type="text" id="repoInput" placeholder="Owner/Repo" value="hmjz100/LinkSwift" />
		<button id="fetchBtn">开始</button>
	</div>
	<div class="controls">
		<input type="text" id="tokenInput" placeholder="经典 Token (必须)" />
		<div class="checkbox-container">
			<input type="checkbox" id="hideZerosCheckbox" checked>
			<label for="hideZerosCheckbox">隐藏零值日期</label>
		</div>
	</div>

	<div id="loader"></div>

	<div class="chart-container">
		<div class="chart-box" id="box-daily">
			<canvas id="dailyChart"></canvas>
		</div>
	</div>
	<div class="chart-container">
		<div class="chart-box" id="box-cum">
			<canvas id="cumChart"></canvas>
		</div>
	</div>

	<div class="grid-container" id="stargazers"></div>

	<div class="footer">
		<!--div id="description">API Forked on <a href="https://www.star-history.com/" target="_blank">Star History</a></div-->
		<div id="description">Code By hmjz100 & DeepSeek / Qwen / GPT / Gemini</div>
	</div>

	<script>
		function getDarkMode() {
			return window.matchMedia('(prefers-color-scheme: dark)').matches;
		}

		function getColorConfig() {
			let dark = getDarkMode();
			return {
				gridColor: dark ? '#444' : '#ccc',
				textColor: dark ? '#eee' : '#333',
				tooltipBackground: dark ? '#fff' : '#333',
				tooltipColor: dark ? '#333' : '#eee'
			};
		}

		let fetchBtn = document.getElementById('fetchBtn');
		let repoInput = document.getElementById('repoInput');
		let tokenInput = document.getElementById('tokenInput');
		let hideZerosCheckbox = document.getElementById('hideZerosCheckbox'); // 获取新的复选框
		let loader = document.getElementById('loader');
		let stargazers = document.getElementById('stargazers');
		let dailyChart, cumChart;

		fetchBtn.addEventListener('click', async () => {
			let repo = repoInput.value.trim();
			let token = tokenInput.value.trim();
			let hideZeros = hideZerosCheckbox.checked; // 获取复选框状态

			if (!repo) return alert('请输入 owner/repo');

			// 取消初始居中，进入加载状态
			document.body.classList.add('centered');
			fetchBtn.disabled = true;
			repoInput.disabled = true;
			tokenInput.disabled = true;
			hideZerosCheckbox.disabled = true;
			fetchBtn.textContent = 'Loading…';
			loader.style.display = 'block';
			document.querySelectorAll('.chart-container').forEach(c => c.style.display = 'none');
			stargazers.innerHTML = '';

			try {
				let url = `?action=get_stars_list&repos=${encodeURIComponent(repo)}`;
				if (token) {
					url += `&token=${encodeURIComponent(token)}`;
				}

				let res = await fetch(url);
				if (!res.ok) {
					// 检查响应是否为 JSON 格式
					let errorData, contentType = res.headers.get('content-type');
					if (contentType && contentType.includes('application/json')) {
						try { errorData = await res.json() } catch {}
					}
					throw new Error(errorData?.error || `HTTP ${res.status}`);
				}
				let stars = await res.json();
				if (stars?.error) {
					throw new Error(stars.error);
				}
				stars = stars.sort((a, b) => new Date(a.starred_at) - new Date(b.starred_at));

				// 传递 hideZeros 状态给 processData
				let { days, daily, cumulative } = processData(stars, hideZeros);

				// 隐藏 loader，显示图表容器
				document.body.classList.remove('centered');
				document.querySelectorAll('.controls').forEach(c => c.style.display = 'flex');
				document.querySelectorAll('.chart-container').forEach(c => c.style.display = 'block');
				renderStargazers(stars);

				// 确保容器可见后再 new Chart，保证动画正常
				requestAnimationFrame(() => {
					drawCharts(days, daily, cumulative);
				});
			} catch (e) {
				alert('Error: ' + e.message);
			} finally {
				loader.style.display = '';
				repoInput.disabled = false;
				tokenInput.disabled = false;
				hideZerosCheckbox.disabled = false;
				fetchBtn.disabled = false;
				fetchBtn.textContent = '开始';
			}
		});

		/**
		 * @param {Array<Object>} stars - 原始星标数据
		 * @param {boolean} hideZeros - 是否隐藏没有 star 的日子
		 */
		function processData(stars, hideZeros) {
			let dayCounts = {};

			if (stars.length === 0) {
				return { days: [], daily: [], cumulative: [] };
			}

			// 1. 统计每天的 star 数量
			for (let { starred_at } of stars) {
				const date = new Date(starred_at);
				// 使用 UTC 时间，避免客户端时区差异影响日期分组
				const year = date.getUTCFullYear();
				const month = String(date.getUTCMonth() + 1).padStart(2, '0');
				const day = String(date.getUTCDate()).padStart(2, '0');
				const dateStr = `${year}-${month}-${day}`;
				dayCounts[dateStr] = (dayCounts[dateStr] || 0) + 1;
			}

			const datesWithStars = Object.keys(dayCounts).sort();

			let days = [];
			let daily = [];
			let cumulative = [];

			if (hideZeros) {
				// 模式 A: 隐藏零值，只保留有数据的日期
				days = datesWithStars;
				daily = days.map(d => dayCounts[d] || 0);

				// 累计数量计算 (基于稀疏数据)
				let sum = 0;
				for (let i = 0; i < daily.length; i++) {
					sum += daily[i];
					cumulative.push(sum);
				}

			} else {
				// 模式 B: 显示所有连续日期 (包括零值)
				const startDate = new Date(datesWithStars[0]);
				const endDate = new Date(datesWithStars[datesWithStars.length - 1]);

				const currentDate = new Date(startDate);

				while (currentDate <= endDate) {
					// 确保使用 UTC 避免时区跳变
					const year = currentDate.getUTCFullYear();
					const month = String(currentDate.getUTCMonth() + 1).padStart(2, '0');
					const day = String(currentDate.getUTCDate()).padStart(2, '0');
					const dateStr = `${year}-${month}-${day}`;

					days.push(dateStr);

					// 每日 star 数量（包括 0）
					const count = dayCounts[dateStr] || 0;
					daily.push(count);

					// 推进到下一天
					currentDate.setUTCDate(currentDate.getUTCDate() + 1);
				}

				// 累积数量计算 (基于连续数据)
				let sum = 0;
				cumulative = daily.map(count => {
					sum += count;
					return sum;
				});
			}

			return { days, daily, cumulative };
		}

		function drawCharts(days, daily, cumulative) {
			let { gridColor, textColor, tooltipBackground, tooltipColor } = getColorConfig();

			// --- 动态计算宽度逻辑 ---
			const dataPoints = days.length;
			// 设定每个数据点最小宽度 (像素)。隐藏零值时，点会少，但需要更宽的间距来显示标签。
			const minPixelsPerPoint = 10;
			// 获取容器当前的显示宽度 (clientWidth 减去 padding)
			const containerWidth = document.querySelector('.chart-container').clientWidth;
			// 计算实际需要的宽度：取 (数据点 * 最小宽度) 和 (容器宽度) 中的较大值
			const chartWidth = Math.max(dataPoints * minPixelsPerPoint, containerWidth - 20);

			document.getElementById('box-daily').style.width = `${chartWidth}px`;
			document.getElementById('box-cum').style.width = `${chartWidth}px`;
			// ------------------------

			let commonOpts = {
				responsive: true,
				maintainAspectRatio: false,
				scales: {
					x: {
						title: { display: false, text: '日期 / Date', color: textColor },
						ticks: {
							color: textColor,
							maxRotation: 60,
							minRotation: 0
						},
						grid: { color: gridColor }
					},
					y: {
						title: { display: true, text: '星标 / Star', color: textColor },
						ticks: { color: textColor },
						grid: { color: gridColor },
						beginAtZero: true
					}
				},
				plugins: {
					legend: { display: false },
					tooltip: {
						titleColor: tooltipColor,
						bodyColor: tooltipColor,
						backgroundColor: tooltipBackground
					}
				},
				layout: {
					padding: 10
				}
			};

			// 日均星标
			if (dailyChart) {
				dailyChart.data.labels = days;
				dailyChart.data.datasets[0].data = daily;
				dailyChart.options = commonOpts;
				dailyChart.resize();
				dailyChart.update();
			} else {
				let ctx1 = document.getElementById('dailyChart').getContext('2d');
				dailyChart = new Chart(ctx1, {
					type: 'bar',
					data: {
						labels: days,
						datasets: [{
							label: '日均星标',
							data: daily,
							backgroundColor: '#574AB8'
						}]
					},
					options: commonOpts
				});
			}

			// 累积星标
			if (cumChart) {
				cumChart.data.labels = days;
				cumChart.data.datasets[0].data = cumulative;
				cumChart.options = commonOpts;
				cumChart.resize();
				cumChart.update();
			} else {
				let ctx2 = document.getElementById('cumChart').getContext('2d');
				cumChart = new Chart(ctx2, {
					type: 'line',
					data: {
						labels: days,
						datasets: [{
							label: '累积星标',
							data: cumulative,
							borderColor: '#574AB8',
							backgroundColor: '#574AB833',
							fill: true,
							tension: 0.3,
							pointRadius: 2,
							pointHoverRadius: 5
						}]
					},
					options: commonOpts
				});
			}
		}

		function renderStargazers(stars) {
			stars = stars.sort((a, b) => new Date(b.starred_at) - new Date(a.starred_at));
			stargazers.innerHTML = stars.map(s => {
				let time = new Date(s.starred_at).toLocaleString();
				if (s.user?.avatar_url) {
					let avatar = new URL("https://images.weserv.nl/");
					avatar.searchParams.set("url", s.user.avatar_url.split("?")[0]);
					avatar.searchParams.set("w", 50);
					if (!!window.devicePixelRatio) avatar.searchParams.set("dpr", window.devicePixelRatio);
					s.user.avatar_url = avatar.href;
				}
				return `<a href="${s.user.html_url}" target="_blank" class="stargazer-item">
					<img class="lazyload avatar" data-original="${s.user.avatar_url}" alt="${s.user.login}" />
					<div class="info">
						<div class="login">${s.user.login}</div>
						<div class="time">
							<span><svg class="icon" width="16" height="16" viewBox="0 0 16 16" fill="currentColor" style="display: inline-block; vertical-align: text-bottom;"><path d="M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0ZM1.5 8a6.5 6.5 0 1 0 13 0 6.5 6.5 0 0 0-13 0Zm7-3.25v2.992l2.028.812a.75.75 0 0 1-.557 1.392l-2.5-1A.751.751 0 0 1 7 8.25v-3.5a.75.75 0 0 1 1.5 0Z"></path></svg></span>
							<span>${time}</span>
						</div>
					</div>
				</a>`;
			}).join('');

			$('img.lazyload').lazyload({
				effect: 'fadeIn',
				threshold: 500,
				effectspeed: 300,
				skip_invisible: true
			});
		}

		// 响应主题切换
		if (getDarkMode()) document.body.classList.add('dark');
		window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
			document.body.classList.toggle('dark', e.matches);
			if (dailyChart && cumChart) {
				drawCharts(dailyChart.data.labels, dailyChart.data.datasets[0].data, cumChart.data.datasets[0].data);
			}
		});

		// 在页面加载时从 localStorage 恢复 token
		document.addEventListener('DOMContentLoaded', () => {
			const savedToken = localStorage.getItem('githubToken');
			if (savedToken) {
				document.getElementById('tokenInput').value = savedToken;
			}
		});

		// 监听 token 输入框变化，保存或删除 localStorage
		document.getElementById('tokenInput').addEventListener('input', (e) => {
			const token = e.target.value.trim();
			if (token) {
				// 如果有值，保存到 localStorage
				localStorage.setItem('githubToken', token);
			} else {
				// 如果为空，删除 localStorage 项
				localStorage.removeItem('githubToken');
			}
		});
	</script>
</body>