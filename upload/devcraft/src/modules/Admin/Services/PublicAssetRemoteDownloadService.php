<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Services;

use DevCraft\Core\Config\Paths;
use RuntimeException;

/**
 * Загрузка внешнего HTTPS CSS/JS на сервер (лимиты v1).
 */
final class PublicAssetRemoteDownloadService {

	private const int TIMEOUT_SEC = 10;

	private const int MAX_BYTES = 2_097_152;

	/**
	 * @return string Относительный путь от ROOT_DIR к локальной копии
	 */
	public function download(string $url, string $kind): string {
		$url = trim($url);

		if (!str_starts_with(strtolower($url), 'https://')) {
			throw new RuntimeException(__('Разрешены только HTTPS URL'));
		}

		$parts = parse_url($url);

		if ($parts === false || empty($parts['host'])) {
			throw new RuntimeException(__('Некорректный URL'));
		}

		$host    = $this->normalizeHost((string) $parts['host']);
		$port    = (int) ($parts['port'] ?? 443);
		$resolve = $this->resolvePin($host, $port);

		if (!function_exists('curl_init')) {
			throw new RuntimeException(__('На сервере нет расширения PHP curl'));
		}

		$ch = curl_init($url);

		if ($ch === false) {
			throw new RuntimeException(__('Не удалось инициализировать curl'));
		}

		$buffer   = '';
		$oversize = false;

		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => self::TIMEOUT_SEC,
			CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SEC,
			CURLOPT_USERAGENT      => 'DevCraftPublicAssets/1.0',
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_RESOLVE        => [$resolve],
			CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$buffer, &$oversize): int {
				$len = strlen($chunk);

				if (strlen($buffer) + $len > self::MAX_BYTES) {
					$allowed = self::MAX_BYTES - strlen($buffer);

					if ($allowed > 0) {
						$buffer .= substr($chunk, 0, $allowed);
					}

					$oversize = true;

					return 0;
				}

				$buffer .= $chunk;

				return $len;
			},
		]);

		$ok        = curl_exec($ch);
		$code      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
		$primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
		curl_close($ch);

		if ($primaryIp !== '' && $this->isBlockedIp($primaryIp)) {
			throw new RuntimeException(__('Запрещён адрес назначения'));
		}

		if ($ok === false || $code < 200 || $code >= 300) {
			throw new RuntimeException(__('Не удалось загрузить файл по URL'));
		}

		if ($oversize || strlen($buffer) > self::MAX_BYTES) {
			throw new RuntimeException(__('Файл превышает лимит 2 МиБ'));
		}

		$this->assertAllowedContentType($kind, $contentType, $url);

		$dir = Paths::cache() . '/public_assets/remote';
		(new PublicAssetBundleCacheService())->ensureCacheDir();

		if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
			throw new RuntimeException(__('Не удалось создать каталог для внешних ресурсов'));
		}

		$ext  = $kind === 'css' ? 'css' : 'js';
		$hash = hash('sha256', $url);
		$file = $dir . '/' . $hash . '.' . $ext;

		if (@file_put_contents($file, $buffer) === false) {
			throw new RuntimeException(__('Не удалось сохранить загруженный файл'));
		}

		return ltrim(str_replace(ROOT_DIR, '', $file), '/\\');
	}

	/**
	 * Строка CURLOPT_RESOLVE: host:port:ip (только публичные адреса).
	 */
	private function resolvePin(string $host, int $port): string {
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			if ($this->isBlockedIp($host)) {
				throw new RuntimeException(__('Запрещён адрес назначения'));
			}

			$ip = $host;
		} else {
			$records = $this->dnsRecords($host);

			if ($records === []) {
				throw new RuntimeException(__('Не удалось разрешить имя хоста'));
			}

			$ip = null;

			foreach ($records as $candidate) {
				if ($candidate !== '' && !$this->isBlockedIp($candidate)) {
					$ip = $candidate;
					break;
				}
			}

			if ($ip === null) {
				throw new RuntimeException(__('Запрещён адрес назначения'));
			}
		}

		$addr        = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip;
		$resolveHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;

		return $resolveHost . ':' . $port . ':' . $addr;
	}

	/**
	 * @return list<string>
	 */
	private function dnsRecords(string $host): array {
		$out = [];

		if (function_exists('dns_get_record')) {
			$records = @dns_get_record($host, DNS_A + DNS_AAAA);

			if (is_array($records)) {
				foreach ($records as $row) {
					if (!is_array($row)) {
						continue;
					}

					if (isset($row['ip']) && is_string($row['ip'])) {
						$out[] = $row['ip'];
					}

					if (isset($row['ipv6']) && is_string($row['ipv6'])) {
						$out[] = $row['ipv6'];
					}
				}
			}
		}

		if ($out === []) {
			$fallback = @gethostbynamel($host);

			if (is_array($fallback)) {
				$out = array_values(array_filter($fallback, 'is_string'));
			}
		}

		return array_values(array_unique($out));
	}

	private function isBlockedIp(string $ip): bool {
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
		}

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
		}

		return true;
	}

	private function normalizeHost(string $host): string {
		$host = strtolower(trim($host));

		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}

		return rtrim($host, '.');
	}

	private function assertAllowedContentType(string $kind, string $contentType, string $url): void {
		$ct   = strtolower(trim(explode(';', $contentType)[0] ?? ''));
		$path = (string) (parse_url($url, PHP_URL_PATH) ?? '');

		$allowed = $kind === 'css'
			? ['text/css', 'application/css', 'text/plain', '']
			: ['application/javascript', 'text/javascript', 'application/x-javascript', 'text/plain', ''];

		if (in_array($ct, $allowed, true)) {
			return;
		}

		if (($kind === 'css' && str_ends_with(strtolower($path), '.css'))
			|| ($kind === 'js' && (str_ends_with(strtolower($path), '.js') || str_ends_with(strtolower($path), '.mjs')))) {
			return;
		}

		throw new RuntimeException(__('Недопустимый Content-Type для ресурса'));
	}

}
