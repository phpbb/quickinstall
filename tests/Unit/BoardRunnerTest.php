<?php

namespace QuickInstall\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuickInstall\Sandbox\BoardRunner;
use QuickInstall\Sandbox\Project;
use QuickInstall\Tests\Support\TempProjectTrait;
use RuntimeException;

class BoardRunnerTest extends TestCase
{
	use TempProjectTrait;

	public function testStatusReportsMissingWhenComposeFileDoesNotExist(): void
	{
		[$project] = $this->projectWithBoard();

		self::assertSame('missing', (new TestBoardRunner($project))->status('demo'));
	}

	public function testStatusReportsDockerStates(): void
	{
		[$project] = $this->projectWithBoard();
		$this->writeCompose($project);
		$runner = new TestBoardRunner($project);
		$runner->captures = [
			['exit_code' => 0, 'output' => "web\ndb\n"],
			['exit_code' => 0, 'output' => "web\n"],
		];

		self::assertSame('partial', $runner->status('demo'));

		$runner->captures = [
			['exit_code' => 0, 'output' => "web\ndb\n"],
			['exit_code' => 0, 'output' => "web\ndb\n"],
		];

		self::assertSame('running', $runner->status('demo'));

		$runner->captures = [
			['exit_code' => 0, 'output' => "web\n"],
			['exit_code' => 0, 'output' => ""],
		];

		self::assertSame('stopped', $runner->status('demo'));
	}

	public function testStatusReportsErrorsAndStoppedWhenNoServicesExist(): void
	{
		[$project] = $this->projectWithBoard();
		$this->writeCompose($project);
		$runner = new TestBoardRunner($project);
		$runner->captures = [
			['exit_code' => 1, 'output' => 'docker failed'],
		];

		self::assertSame('error', $runner->status('demo'));

		$runner->captures = [
			['exit_code' => 0, 'output' => "\n"],
		];

		self::assertSame('stopped', $runner->status('demo'));
	}

	public function testStopPurgeCacheAndRecreateWebRunExpectedDockerCommands(): void
	{
		[$project] = $this->projectWithBoard();
		$runner = new TestBoardRunner($project);

		$runner->stop('demo');
		$runner->purgeCache('demo');
		$runner->recreateWeb('demo');

		self::assertSame('stop', end($runner->runs[0]));
		self::assertSame('php bin/phpbbcli.php cache:purge', end($runner->runs[1]));
		self::assertSame(['up', '-d', '--force-recreate', 'web'], array_slice($runner->runs[2], -4));
	}

	public function testUninstallExtensionDisablesPurgesAndClearsCache(): void
	{
		[$project] = $this->projectWithBoard();
		$runner = new TestBoardRunner($project);
		$runner->captures = [['exit_code' => 2, 'output' => 'already disabled']];

		$runner->uninstallExtension('demo', 'vendor/demo');

		self::assertSame(['extension:disable', 'vendor/demo'], array_slice($runner->capturedCommands[0], -2));
		self::assertSame(['extension:purge', 'vendor/demo'], array_slice($runner->runs[0], -2));
		self::assertSame('php bin/phpbbcli.php cache:purge', end($runner->runs[1]));
	}

	public function testUninstallStyleCopiesAndRunsPhpbbCleanupScript(): void
	{
		[$project] = $this->projectWithBoard();
		$runner = new TestBoardRunner($project);

		$runner->uninstallStyle('demo', 'custom');

		self::assertSame('web:/tmp/qi_style_uninstall.php', end($runner->runs[0]));
		self::assertSame(['php', '/tmp/qi_style_uninstall.php', 'custom'], array_slice($runner->runs[1], -3));
		self::assertFileExists($project->runtimePath('demo') . '/style-uninstall.php');
	}

	public function testUninstallLanguageCopiesAndRunsPhpbbCleanupScript(): void
	{
		[$project] = $this->projectWithBoard();
		$runner = new TestBoardRunner($project);

		$runner->uninstallLanguage('demo', 'de');

		self::assertSame('web:/tmp/qi_language_uninstall.php', end($runner->runs[0]));
		self::assertSame(['php', '/tmp/qi_language_uninstall.php', 'de'], array_slice($runner->runs[1], -3));
		$script = $project->runtimePath('demo') . '/language-uninstall.php';
		self::assertFileExists($script);
		self::assertStringContainsString('DELETE FROM', file_get_contents($script));
		self::assertStringContainsString('Cannot uninstall the default language.', file_get_contents($script));
	}

	public function testDestroyRunsComposeDownAndRemovesBoardData(): void
	{
		[$project] = $this->projectWithBoard();
		$boardPath = $project->boardPath('demo');
		$runtimePath = $project->runtimePath('demo');
		$dbPath = $project->dbPath('demo');
		mkdir($boardPath, 0775, true);
		mkdir($runtimePath, 0775, true);
		mkdir($dbPath, 0775, true);
		$this->writeCompose($project);

		$runner = new TestBoardRunner($project);
		$runner->destroy('demo');

		self::assertSame(['down', '--volumes', '--remove-orphans', '--rmi', 'local'], array_slice($runner->runs[0], -5));
		self::assertDirectoryDoesNotExist($boardPath);
		self::assertDirectoryDoesNotExist($runtimePath);
		self::assertDirectoryDoesNotExist($dbPath);
		self::assertSame([], $project->boards());
	}

	public function testSeedRejectsUnknownAction(): void
	{
		[$project] = $this->projectWithBoard();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unknown seed action: nope');

		(new TestBoardRunner($project))->seed('demo', 'tiny', 1, 'nope');
	}

	public function testSeedResetDeletesMarkerAndReplaceWritesMarker(): void
	{
		[$project] = $this->projectWithBoard();
		mkdir($project->runtimePath('demo'), 0775, true);
		$marker = $project->runtimePath('demo') . '/seeded-tiny';
		file_put_contents($marker, 'old');
		$runner = new TestBoardRunner($project);

		$runner->seed('demo', 'tiny', 2, 'reset');

		self::assertFileDoesNotExist($marker);
		self::assertSame(['demo', 'tiny', 2, 'reset'], $runner->seedRuns[0]);

		$runner->seed('demo', 'tiny', 3, 'replace');

		self::assertFileExists($marker);
		self::assertSame(['demo', 'tiny', 3, 'replace'], $runner->seedRuns[1]);
	}

	public function testRunSeederRaisesPhpMemoryLimit(): void
	{
		[$project] = $this->projectWithBoard();
		mkdir($project->runtimePath('demo'), 0775, true);
		$runner = new CommandCapturingBoardRunner($project);

		$runner->runSeederForTest('demo', 'load-test', 1, 'replace');

		self::assertCount(3, $runner->runs);
		self::assertSame(['mkdir', '-p', '/tmp/qi-seed-runtime'], array_slice($runner->runs[0], -3));
		self::assertStringEndsWith('/seed-runtime/.', $runner->runs[1][5]);
		self::assertSame('web:/tmp/qi-seed-runtime', $runner->runs[1][6]);
		self::assertSame(
			['exec', '-T', '-e', 'QUICKINSTALL_SEED_RUNTIME=1', 'web'],
			array_slice($runner->runs[2], 4, 5)
		);
		self::assertSame(
			['php', '-d', 'memory_limit=512M', '/tmp/qi-seed-runtime/run.php', 'load-test', '1', 'replace'],
			array_slice($runner->runs[2], -7)
		);
	}

	public function testDevelopmentPresetUsesSameSeederPackage(): void
	{
		[$project] = $this->projectWithBoard();
		mkdir($project->runtimePath('demo'), 0775, true);
		$runner = new CommandCapturingBoardRunner($project);

		$runner->runSeederForTest('demo', 'development', 4, 'replace');

		self::assertCount(3, $runner->runs);
		self::assertSame(['mkdir', '-p', '/tmp/qi-seed-runtime'], array_slice($runner->runs[0], -3));
		self::assertStringEndsWith('/seed-runtime/.', $runner->runs[1][5]);
		self::assertSame('web:/tmp/qi-seed-runtime', $runner->runs[1][6]);
		self::assertSame(
			['php', '-d', 'memory_limit=512M', '/tmp/qi-seed-runtime/run.php', 'development', '4', 'replace'],
			array_slice($runner->runs[2], -7)
		);
	}

	public function testServiceStateChecksStoppedContainers(): void
	{
		[$project] = $this->projectWithBoard();
		$runner = new TestBoardRunner($project);
		$runner->captures = [
			['exit_code' => 0, 'output' => '{"State":"exited"}'],
		];

		self::assertSame('exited', $runner->serviceStateForTest('demo', 'web'));
		self::assertContains('-a', $runner->capturedCommands[0]);
	}

	public function testStartRunsDockerWaitsEnablesDebugSeedsAndChecksHttp(): void
	{
		[$project] = $this->projectWithBoard([
			'debug' => true,
			'populate' => 'tiny',
			'phpbb_branch' => '3.2',
			'url' => 'http://localhost:8080/',
		]);
		$boardPath = $project->boardPath('demo');
		mkdir($boardPath, 0775, true);
		file_put_contents($boardPath . '/config.php', "<?php\n// @define('DEBUG_CONTAINER', true);\n?>\n");
		$runner = new TestBoardRunner($project);

		ob_start();
		$runner->start('demo');
		$output = ob_get_clean();

		self::assertSame('', $output);
		self::assertSame(['up', '--build', '-d', '--force-recreate', '--remove-orphans', 'web'], array_slice($runner->runs[0], -6));
		self::assertSame(['demo'], $runner->installedWaits);
		self::assertSame([['demo', 'tiny']], $runner->seedIfNeededRuns);
		self::assertSame([['demo', 'http://localhost:8080/']], $runner->httpWaits);
		self::assertStringContainsString("@define('PHPBB_ENVIRONMENT', 'production');", file_get_contents($boardPath . '/config.php'));
		self::assertStringContainsString("@define('PHPBB_DISPLAY_LOAD_TIME', true);", file_get_contents($boardPath . '/config.php'));
	}

	public function testStartAllowsSqliteDevelopmentSeededBoards(): void
	{
		[$project] = $this->projectWithBoard([
			'db' => 'sqlite',
			'populate' => 'development',
		]);
		$runner = new TestBoardRunner($project);

		$runner->start('demo');

		self::assertSame([['demo', 'development']], $runner->seedIfNeededRuns);
	}

	/** @dataProvider dockerfileLineEndingsProvider */
	public function testStartUpdatesTheOriginalPhp74DockerfileOnce(string $lineEnding): void
	{
		[$project] = $this->projectWithBoard(['php' => '7.4']);
		$this->writeCompose($project);
		$path = $project->runtimePath('demo') . '/Dockerfile';
		$originalDockerfile = <<<'DOCKERFILE'
ARG PHP_VERSION=8.1
FROM php:${PHP_VERSION}-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libonig-dev libpq-dev libsodium-dev libzip-dev zlib1g-dev \
    && docker-php-ext-install mbstring zip \
    && if ! php -m | grep -qi '^sodium$'; then docker-php-ext-install sodium; fi \
    && docker-php-ext-install mysqli pdo_mysql \
    && a2enmod rewrite \
    && for extension in PDO zip zlib sodium json mbstring; do php -m | grep -qi "^${extension}$"; done \
    && rm -rf /var/lib/apt/lists/*

DOCKERFILE;
		$originalDockerfile = str_replace(["\r\n", "\r"], "\n", $originalDockerfile);
		file_put_contents($path, str_replace("\n", $lineEnding, $originalDockerfile));
		$runner = new TestBoardRunner($project);

		$runner->start('demo');

		$dockerfile = file_get_contents($path);
		self::assertStringContainsString('https://archive.debian.org/debian-security bullseye-security main', $dockerfile);
		self::assertStringNotContainsString("\r", $dockerfile);
		self::assertSame("services:\n  web:\n", file_get_contents($project->composePath('demo')));
		touch($path, 946684800);
		$runner->start('demo');
		clearstatcache(true, $path);
		self::assertSame(946684800, filemtime($path));
		self::assertSame($dockerfile, file_get_contents($path));
	}

	public function dockerfileLineEndingsProvider(): array
	{
		return [
			'LF' => ["\n"],
			'CRLF' => ["\r\n"],
		];
	}

	public function testStartPreservesACustomPhp74Dockerfile(): void
	{
		[$project] = $this->projectWithBoard(['php' => '7.4']);
		$this->writeCompose($project);
		$path = $project->runtimePath('demo') . '/Dockerfile';
		$dockerfile = "FROM php:7.4-apache\nRUN apt-get update\n";
		file_put_contents($path, $dockerfile);

		(new TestBoardRunner($project))->start('demo');

		self::assertSame($dockerfile, file_get_contents($path));
	}

	public function testStartUsesLoopbackHealthUrlWhenAvailable(): void
	{
		[$project] = $this->projectWithBoard([
			'url' => 'http://demo.localhost:8080/',
			'health_url' => 'http://127.0.0.1:8080/',
		]);
		$runner = new TestBoardRunner($project);

		$runner->start('demo');

		self::assertSame([['demo', 'http://127.0.0.1:8080/']], $runner->httpWaits);
	}

	public function testStartRejectsHeavySqliteSeededBoards(): void
	{
		[$project] = $this->projectWithBoard([
			'db' => 'sqlite',
			'populate' => 'load-test',
		]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('SQLite boards support populate:none, tiny, or development only');

		(new TestBoardRunner($project))->start('demo');
	}

	public function testStartAddsYamlDebugConfigOnce(): void
	{
		[$project] = $this->projectWithBoard([
			'debug' => true,
			'phpbb_branch' => '3.3',
		]);
		$configPath = $project->boardPath('demo') . '/config/production';
		mkdir($configPath, 0775, true);
		file_put_contents($configPath . '/config.yml', "parameters:\n    existing: true\n");
		$runner = new TestBoardRunner($project);

		$runner->start('demo');
		$runner->start('demo');

		$config = file_get_contents($configPath . '/config.yml');
		self::assertSame(1, substr_count($config, 'debug.load_time: true'));
		self::assertStringContainsString('twig.enable_debug_extension: false', $config);
	}

	private function projectWithBoard(array $overrides = []): array
	{
		$project = new Project($this->createTempProjectRoot());
		$project->init();
		$project->appendBoard($overrides + [
			'name' => 'demo',
			'db' => 'mariadb',
			'debug' => false,
			'populate' => 'none',
			'url' => '',
			'phpbb_branch' => '3.3',
		]);

		return [$project];
	}

	private function writeCompose(Project $project): void
	{
		$runtimePath = $project->runtimePath('demo');
		if (!is_dir($runtimePath))
		{
			mkdir($runtimePath, 0775, true);
		}
		file_put_contents($project->composePath('demo'), "services:\n  web:\n");
	}
}

class CommandCapturingBoardRunner extends BoardRunner
{
	public array $runs = [];

	public function runSeederForTest(string $name, string $preset, int $seed, string $action): void
	{
		$this->runSeeder($name, $preset, $seed, $action);
	}

	protected function run(array $command): void
	{
		$this->runs[] = $command;
	}
}

class TestBoardRunner extends BoardRunner
{
	public array $runs = [];
	public array $captures = [];
	public array $installedWaits = [];
	public array $httpWaits = [];
	public array $seedRuns = [];
	public array $seedIfNeededRuns = [];
	public array $capturedCommands = [];

	protected function run(array $command): void
	{
		$this->runs[] = $command;
	}

	protected function capture(array $command): array
	{
		$this->capturedCommands[] = $command;
		return array_shift($this->captures) ?: ['exit_code' => 0, 'output' => ''];
	}

	public function serviceStateForTest(string $name, string $service): string
	{
		return $this->serviceState($name, $service);
	}

	protected function waitUntilInstalled(string $name): void
	{
		$this->installedWaits[] = $name;
	}

	protected function waitUntilHttpReady(string $name, string $url): void
	{
		$this->httpWaits[] = [$name, $url];
	}

	protected function runSeeder(string $name, string $preset, int $seed, string $action = 'seed'): void
	{
		$this->seedRuns[] = [$name, $preset, $seed, $action];
	}

	protected function seedIfNeeded(string $name, string $preset): void
	{
		$this->seedIfNeededRuns[] = [$name, $preset];
	}
}
