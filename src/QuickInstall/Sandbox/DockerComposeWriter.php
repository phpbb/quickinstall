<?php
/**
 *
 * QuickInstall CLI
 *
 * @copyright (c) 2026 phpBB Limited <https://www.phpbb.com>
 * @license       GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace QuickInstall\Sandbox;

use RuntimeException;

/** Generates the complete Docker runtime scaffold for one board. */
class DockerComposeWriter
{
	private Project $project;

	public function __construct(Project $project)
	{
		$this->project = $project;
	}

	/** Writes compose, image, entrypoint, and installer files for one board. */
	public function write(string $name, array $config): array
	{
		$runtimeDir = $this->project->workspacePath('runtime/' . $name);
		if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir))
		{
			throw new RuntimeException("Unable to create runtime directory: $runtimeDir");
		}

		$installConfig = $runtimeDir . '/install-config.yml';
		$compose = $runtimeDir . '/compose.yml';
		$dockerfile = $runtimeDir . '/Dockerfile';
		$entrypoint = $runtimeDir . '/entrypoint.sh';
		$apacheConfig = $runtimeDir . '/apache.conf';

		$this->writeFile($installConfig, $this->installConfig($name, $config));
		$this->writeFile($compose, $this->compose($name, $config));
		$this->writeFile($dockerfile, $this->dockerfile($config));
		$this->writeFile($entrypoint, $this->entrypoint($config));
		$this->writeFile($apacheConfig, $this->apacheConfig($name, $config));
		if ((PHP_OS_FAMILY !== 'Windows') && !chmod($entrypoint, 0755))
		{
			throw new RuntimeException("Unable to make entrypoint executable: $entrypoint");
		}

		return [
			'compose' => $compose,
			'install_config' => $installConfig,
			'dockerfile' => $dockerfile,
			'entrypoint' => $entrypoint,
			'apache_config' => $apacheConfig,
		];
	}

	/** Updates an existing PHP 7.4 Dockerfile if it still matches the old template. */
	public function upgradeBullseyeDockerfile(string $name, array $board): void
	{
		if (!$this->usesBullseyeArchive($board['php'] ?? ''))
		{
			return;
		}

		$path = $this->project->runtimePath($name) . '/Dockerfile';
		if (!is_file($path) || is_link($path))
		{
			return;
		}

		$contents = file_get_contents($path);
		if ($contents !== false && $this->normalizeLineEndings($contents) === $this->normalizeLineEndings($this->dockerfile($board, true)))
		{
			$this->writeFile($path, $this->dockerfile($board));
		}
	}

	private function normalizeLineEndings(string $contents): string
	{
		return str_replace(["\r\n", "\r"], "\n", $contents);
	}

	private function writeFile(string $path, string $contents): void
	{
		// Containers execute these files as Linux files even when generated on Windows.
		$contents = $this->normalizeLineEndings($contents);
		if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents))
		{
			throw new RuntimeException("Unable to write runtime file: $path");
		}
	}

	private function installConfig(string $name, array $config): string
	{
		$dbms = $this->dbms($config['db']);
		$dbhost = $config['db'] === 'sqlite' ? '/var/www/html/store/phpbb.sqlite' : 'db';
		$dbport = $config['db'] === 'postgres' ? '5432' : ($config['db'] === 'sqlite' ? '' : '3306');
		$adminName = $this->yamlString($config['admin_name']);
		$adminPass = $this->yamlString($config['admin_pass']);
		$adminEmail = $this->yamlString($config['admin_email']);
		$boardName = $this->yamlString($name);
		$serverName = $this->yamlString($config['server_name'] ?? 'localhost');
		$scriptPath = $this->yamlString($config['script_path'] ?? '/');

		return <<<YAML
installer:
  admin:
    name: $adminName
    password: $adminPass
    email: $adminEmail
  board:
    lang: en
    name: $boardName
    description: "QuickInstall test board"
  database:
    dbms: $dbms
    dbhost: "$dbhost"
    dbport: "$dbport"
    dbuser: phpbb
    dbpasswd: phpbb
    dbname: phpbb
    table_prefix: phpbb_
  email:
    enabled: false
    smtp_delivery: false
    smtp_host: ""
    smtp_port: 25
    smtp_user: ""
    smtp_pass: ""
  server:
    cookie_secure: false
    server_protocol: http://
    force_server_vars: true
    server_name: $serverName
    server_port: {$config['port']}
    script_path: $scriptPath
  # phpBB treats an empty list as "enable all available extensions".
  extensions: ["__quickinstall_none__"]

YAML;
	}

	private function compose(string $name, array $config): string
	{
		$dbService = $this->databaseService($config['db'], $name, $config['php'], !empty($config['postgres_data_subdir']));
		$sourcePath = $this->project->sourcePath($config['phpbb_source'] ?? $config['phpbb']);
		$boardPath = $this->project->boardPath($name);
		$extensionVolumes = $this->extensionVolumes($config['extensions'] ?? []);
		$styleVolumes = $this->styleVolumes($config['styles'] ?? []);
		$languageVolumes = $this->languageVolumes($config['languages'] ?? []);
		$cookiePath = $config['cookie_path'] ?? '/';
		$rewriteBase = rtrim($config['script_path'] ?? '/', '/') . '/';
		$dbPath = $this->project->workspacePath('db/' . $name);
		if (!is_dir($dbPath) && !mkdir($dbPath, 0775, true) && !is_dir($dbPath))
		{
			throw new RuntimeException("Unable to create database directory: $dbPath");
		}

		return <<<YAML
services:
  web:
    build:
      context: .
      args:
        PHP_VERSION: "{$config['php']}"
    working_dir: /var/www/html
    ports:
      # Boards are intentionally unavailable to other network devices.
      - "127.0.0.1:{$config['port']}:80"
    volumes:
{$this->bindVolume($sourcePath, '/opt/phpbb-source', true)}{$this->bindVolume($boardPath, '/var/www/html')}{$extensionVolumes}{$styleVolumes}{$languageVolumes}{$this->bindVolume('./install-config.yml', '/opt/quickinstall/install-config.yml', true)}{$this->bindVolume('./entrypoint.sh', '/opt/quickinstall/entrypoint.sh', true)}{$this->bindVolume('./apache.conf', '/etc/apache2/conf-enabled/quickinstall.conf', true)}
    entrypoint: ["/bin/sh", "/opt/quickinstall/entrypoint.sh"]
    depends_on:
      db:
        condition: service_healthy
    environment:
      QUICKINSTALL_PHPBB_VERSION: "{$config['phpbb']}"
      QUICKINSTALL_POPULATE: "{$config['populate']}"
      QUICKINSTALL_BOARD_TIMEZONE: "{$config['board_timezone']}"
      QUICKINSTALL_COOKIE_PATH: "$cookiePath"
      QUICKINSTALL_REWRITE_BASE: "$rewriteBase"

$dbService

YAML;
	}

	private function extensionVolumes(array $extensions): string
	{
		$volumes = '';
		foreach ($extensions as $name => $extension)
		{
			if (($extension['mode'] ?? '') !== 'bind')
			{
				continue;
			}

			$source = $extension['source'] ?? '';
			if ($source === '')
			{
				continue;
			}

			$target = '/var/www/html/ext/' . $name;
			$volumes .= $this->bindVolume($source, $target);
		}

		return $volumes;
	}

	/** Routes a scoped board URL to phpBB's unchanged document root. */
	private function apacheConfig(string $name, array $config): string
	{
		$serverName = $config['server_name'] ?? 'localhost';
		if (empty($config['scoped_path']))
		{
			return "ServerName $serverName\nLimitRequestFieldSize 65536\n";
		}

		$path = '/' . $name;
		$pattern = preg_quote($path, '#');
		return <<<APACHE
ServerName $serverName
LimitRequestFieldSize 65536
RedirectMatch 302 "^/$" "$path/"
RedirectMatch 302 "^$pattern$" "$path/"
Alias "$path/" "/var/www/html/"

APACHE;
	}

	private function styleVolumes(array $styles): string
	{
		$volumes = '';
		foreach ($styles as $name => $style)
		{
			if (($style['mode'] ?? '') !== 'bind')
			{
				continue;
			}

			$source = $style['source'] ?? '';
			if ($source === '')
			{
				continue;
			}

			$target = '/var/www/html/styles/' . $name;
			$volumes .= $this->bindVolume($source, $target);
		}

		return $volumes;
	}

	private function languageVolumes(array $languages): string
	{
		$volumes = '';
		foreach ($languages as $name => $language)
		{
			if (($language['mode'] ?? '') !== 'bind')
			{
				continue;
			}

			$source = $language['source'] ?? '';
			if ($source === '')
			{
				continue;
			}

			$volumes .= $this->bindVolume($source, '/var/www/html/language/' . $name);
		}

		return $volumes;
	}

	private function bindVolume(string $source, string $target, bool $readOnly = false): string
	{
		$volume = "      - type: bind\n";
		$volume .= "        source: {$this->yamlString($source)}\n";
		$volume .= "        target: {$this->yamlString($target)}\n";
		if ($readOnly)
		{
			$volume .= "        read_only: true\n";
		}

		return $volume;
	}

	private function yamlString(string $value): string
	{
		return '"' . str_replace(
			["\\", '"', "\n", "\r", "\t"],
			["\\\\", '\\"', "\\n", "\\r", "\\t"],
			$value
		) . '"';
	}

	private function dockerfile(array $config, bool $beforeBullseyeArchive = false): string
	{
		$extensionInstall = $config['db'] === 'postgres' ? 'docker-php-ext-install pgsql pdo_pgsql' : 'docker-php-ext-install mysqli pdo_mysql';
		$aptSourceSetup = $this->aptSourceSetup($config['php']);
		if (!$beforeBullseyeArchive && $this->usesBullseyeArchive($config['php']))
		{
			$aptSourceSetup = "printf '%s\\n' \\\n"
				. "        'deb https://archive.debian.org/debian bullseye main' \\\n"
				. "        'deb https://archive.debian.org/debian bullseye-updates main' \\\n"
				. "        'deb https://archive.debian.org/debian-security bullseye-security main' > /etc/apt/sources.list \\\n"
				. "    && ";
		}
		$sodiumInstall = version_compare($config['php'], '7.2', '>=') ? "    && if ! php -m | grep -qi '^sodium$'; then docker-php-ext-install sodium; fi \\\n" : '';
		$requiredExtensions = version_compare($config['php'], '7.2', '>=') ? 'PDO zip zlib sodium json mbstring' : 'PDO zip zlib json mbstring';
		$packages = version_compare($config['php'], '7.2', '>=') ? 'git unzip libonig-dev libpq-dev libsodium-dev libzip-dev zlib1g-dev' : 'git unzip libonig-dev libpq-dev libzip-dev zlib1g-dev';

		return <<<DOCKERFILE
ARG PHP_VERSION=8.1
FROM php:\${PHP_VERSION}-apache

RUN {$aptSourceSetup}apt-get update \\
    && apt-get install -y --no-install-recommends $packages \\
    && docker-php-ext-install mbstring zip \\
{$sodiumInstall}    && $extensionInstall \\
    && a2enmod rewrite \\
    && for extension in $requiredExtensions; do php -m | grep -qi "^\${extension}$"; done \\
    && rm -rf /var/lib/apt/lists/*

DOCKERFILE;
	}

	private function usesBullseyeArchive(string $phpVersion): bool
	{
		return preg_match('/^7\.4(?:\.\d+)?$/D', $phpVersion) === 1;
	}

	private function aptSourceSetup(string $phpVersion): string
	{
		if (version_compare($phpVersion, '7.4', '>='))
		{
			return '';
		}

		return "sed -i 's|http://deb.debian.org/debian|http://archive.debian.org/debian|g' /etc/apt/sources.list \\\n"
			. "    && sed -i '/debian-security/d' /etc/apt/sources.list \\\n"
			. "    && echo 'Acquire::Check-Valid-Until \"false\";' > /etc/apt/apt.conf.d/99quickinstall-archive \\\n"
			. "    && ";
	}

	private function entrypoint(array $config): string
	{
		$ownershipCommand = $this->ownershipCommand($config);

		$entrypoint = <<<'SH'
set -eu

if [ ! -f /var/www/html/common.php ]; then
	if [ ! -f /opt/phpbb-source/common.php ]; then
		echo "phpBB source missing at /opt/phpbb-source. Run qi source:fetch first."
		exit 1
	fi

	cp -R /opt/phpbb-source/. /var/www/html/
	__QUICKINSTALL_OWNERSHIP_COMMAND__
fi

if [ -f /var/www/html/config.php ] && [ ! -s /var/www/html/config.php ]; then
	rm -f /var/www/html/config.php
fi

if [ "${QUICKINSTALL_REWRITE_BASE:-/}" != "/" ] && [ -f /var/www/html/.htaccess ]; then
	sed -i "s|^#RewriteBase /$|RewriteBase ${QUICKINSTALL_REWRITE_BASE}|" /var/www/html/.htaccess
fi

if [ ! -s /var/www/html/config.php ] && [ -f /var/www/html/install/phpbbcli.php ]; then
	php /var/www/html/install/phpbbcli.php install /opt/quickinstall/install-config.yml
	rm -rf /var/www/html/install
	php /var/www/html/bin/phpbbcli.php config:set cookie_path "${QUICKINSTALL_COOKIE_PATH:-/}"
	if php -r 'try { new DateTimeZone((string) getenv("QUICKINSTALL_BOARD_TIMEZONE")); } catch (Exception $e) { exit(1); }'; then
		php /var/www/html/bin/phpbbcli.php config:set board_timezone "$QUICKINSTALL_BOARD_TIMEZONE"
	else
		echo "Host timezone '$QUICKINSTALL_BOARD_TIMEZONE' is unsupported by this PHP runtime; using UTC."
		php /var/www/html/bin/phpbbcli.php config:set board_timezone UTC
	fi
	__QUICKINSTALL_OWNERSHIP_COMMAND__
fi

apache2-foreground
SH;

		return str_replace('__QUICKINSTALL_OWNERSHIP_COMMAND__', $ownershipCommand, $entrypoint);
	}

	/** Builds an ownership command that does not enter host bind mounts. */
	private function ownershipCommand(array $config): string
	{
		$mountTargets = [];
		foreach (($config['extensions'] ?? []) as $name => $extension)
		{
			if (($extension['mode'] ?? '') === 'bind' && ($extension['source'] ?? '') !== '')
			{
				$mountTargets[] = '/var/www/html/ext/' . $name;
			}
		}
		foreach (($config['styles'] ?? []) as $name => $style)
		{
			if (($style['mode'] ?? '') === 'bind' && ($style['source'] ?? '') !== '')
			{
				$mountTargets[] = '/var/www/html/styles/' . $name;
			}
		}
		foreach (($config['languages'] ?? []) as $name => $language)
		{
			if (($language['mode'] ?? '') === 'bind' && ($language['source'] ?? '') !== '')
			{
				$mountTargets[] = '/var/www/html/language/' . $name;
			}
		}

		$command = 'find /var/www/html';
		foreach ($mountTargets as $target)
		{
			$command .= " \\\n\t\t-path " . $this->shellString($target) . ' -prune -o';
		}
		$command .= " \\\n\t\t-exec chown www-data:www-data {} +";

		return $command;
	}

	/** Quotes one string for the generated POSIX shell script. */
	private function shellString(string $value): string
	{
		return "'" . str_replace("'", "'\"'\"'", $value) . "'";
	}

	private function databaseService(string $db, string $name, string $phpVersion, bool $postgresDataSubdir): string
	{
		$dbPath = '../../db/' . $name;
		switch ($db)
		{
			case 'mysql':
				$image = 'mysql:8.0';
				$command = version_compare($phpVersion, '7.4.4', '<') ? "    command: [\"--default-authentication-plugin=mysql_native_password\"]\n" : '';
				break;
			case 'postgres':
				$pgdata = $postgresDataSubdir ? "      PGDATA: \"/var/lib/postgresql/data/pgdata\"\n" : '';
				return <<<YAML
  db:
    image: postgres:16
    environment:
      POSTGRES_DB: phpbb
      POSTGRES_USER: phpbb
      POSTGRES_PASSWORD: phpbb
{$pgdata}    volumes:
{$this->bindVolume($dbPath, '/var/lib/postgresql/data')}
    healthcheck:
      test: ["CMD-SHELL", "psql -U phpbb -d phpbb -tAc 'SELECT 1' 2>/dev/null | grep -qx 1"]
      interval: 5s
      timeout: 5s
      retries: 20
YAML;
			case 'sqlite':
				return <<<YAML
  db:
    image: busybox
    command: ["sh", "-c", "sleep infinity"]
    healthcheck:
      test: ["CMD", "true"]
      interval: 5s
      timeout: 5s
      retries: 1
YAML;
			case 'mariadb':
			default:
				$image = 'mariadb:10.11';
				$command = '';
				break;
		}
		return <<<YAML
  db:
    image: $image
{$command}    environment:
      MYSQL_DATABASE: phpbb
      MYSQL_USER: phpbb
      MYSQL_PASSWORD: phpbb
      MYSQL_ROOT_PASSWORD: root
    volumes:
{$this->bindVolume($dbPath, '/var/lib/mysql')}
    healthcheck:
      test: ["CMD-SHELL", "mysqladmin ping -h localhost -u root -proot"]
      interval: 5s
      timeout: 5s
      retries: 20
YAML;
	}

	private function dbms(string $db): string
	{
		switch ($db)
		{
			case 'postgres':
				return 'postgres';
			case 'sqlite':
				return 'sqlite3';
			case 'mysql':
			case 'mariadb':
			default:
				return 'mysqli';
		}
	}
}
