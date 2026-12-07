<?php

namespace QuickInstall\Tests\Unit;

use PHPUnit\Framework\TestCase;
use QuickInstall\Sandbox\Project;
use QuickInstall\Sandbox\SourceProvider;
use QuickInstall\Sandbox\SourceService;
use QuickInstall\Tests\Support\TempProjectTrait;

class SourceProviderTest extends TestCase
{
	use TempProjectTrait;

	public function testAddComposerExactVersionRegistersSource(): void
	{
		$project = $this->project();

		$source = (new TestSourceProvider($project))->add('3.3.19', 'composer', null);

		self::assertSame('3.3.19', $source['source_key']);
		self::assertSame('phpbb/phpbb', $source['package']);
		self::assertSame('8.2', $source['php']);
		self::assertNull($source['url']);
		self::assertSame($source, $project->readJson('sources.json', [])['3.3.19']);
	}

	/**
	 * @dataProvider phpRequirementProvider
	 */
	public function testEnsureDownloadedSourceAddsPhpRequirementMetadata(string $requirement, string $expectedRuntime): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.19', $requirement);

		$source = (new TestSourceProvider($project))->ensure('3.3.19');

		self::assertSame($requirement, $source['php_requirement']);
		self::assertSame($expectedRuntime, $source['php']);
		self::assertSame($expectedRuntime, $project->readJson('sources.json', [])['3.3.19']['php']);
	}

	public function testEnsureRegisteredCustomSourceByKey(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, 'fork', '^8.1', [
			'version' => 'vendor/fork',
			'source_key' => 'fork',
			'phpbb_branch' => 'custom',
		]);

		$source = (new TestSourceProvider($project))->ensure('fork');

		self::assertSame('fork', $source['source_key']);
		self::assertSame('^8.1', $source['php_requirement']);
	}

	public function testEnsureRegisteredGitSourceDetectsPhpbbVersionRuntime(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, 'topic-123', '>=5.5.9', [
			'version' => 'topic/123',
			'source_key' => 'topic-123',
			'branch' => 'topic/123',
			'phpbb_branch' => 'custom',
			'status' => 'experimental',
			'type' => 'git',
			'url' => 'https://example.test/phpbb.git',
		], '3.3.0');

		$source = (new TestSourceProvider($project))->ensure('topic-123');

		self::assertSame('3.3.0', $source['detected_phpbb_version']);
		self::assertSame('3.3', $source['phpbb_branch']);
		self::assertSame('7.4', $source['php']);
		self::assertSame('7.4', $project->readJson('sources.json', [])['topic-123']['php']);
	}

	public function testEnsureRegisteredGitSourceRequiresDetectedPhpbbVersion(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, 'unknown-branch', '>=7.4', [
			'type' => 'git',
			'url' => 'https://example.test/phpbb.git',
		]);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unable to determine phpBB version from Git source');

		(new TestSourceProvider($project))->ensure('unknown-branch');
	}

	public function testFetchComposerBuildsCreateProjectCommand(): void
	{
		$project = $this->project();
		$provider = new TestSourceProvider($project);

		$provider->fetch([
			'type' => 'composer',
			'constraint' => '3.3.19',
			'path' => $project->sourcePath('3.3.19'),
		]);

		self::assertSame('composer-bin', $provider->runs[0]['command'][0]);
		self::assertContains('create-project', $provider->runs[0]['command']);
		self::assertContains('phpbb/phpbb', $provider->runs[0]['command']);
		self::assertContains('3.3.19', $provider->runs[0]['command']);
		self::assertSame(dirname($project->sourcePath('3.3.19')), $provider->runs[0]['cwd']);
		self::assertCount(1, $provider->runs);
		self::assertFileExists($project->sourcePath('3.3.19') . '/vendor/autoload.php');
	}

	public function testEnsureRepairsIncompleteComposerCacheWithLegacyPlugin(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.5', '^7.1.3', ['php' => '7.4']);
		$path = $project->sourcePath('3.3.5');
		unlink($path . '/vendor/autoload.php');
		file_put_contents($path . '/partial.txt', 'old source');
		$service = new SourceService($project);
		self::assertFalse($service->list()[0]['downloaded']);

		$provider = new LegacyPluginSourceProvider($project);
		$source = $provider->ensure('3.3.5');

		self::assertSame($path, $source['path']);
		self::assertSame('7.4', $source['php']);
		self::assertFileExists($path . '/vendor/autoload.php');
		self::assertFileDoesNotExist($path . '/partial.txt');
		self::assertSame($provider->lock, file_get_contents($path . '/composer.lock'));
		self::assertSame(['composer-bin', 'config', '--no-interaction', 'allow-plugins.composer/package-versions-deprecated', 'true'], $provider->runs[1]['command']);
		self::assertSame(['composer-bin', 'install', '--no-interaction', '--ignore-platform-reqs'], $provider->runs[2]['command']);
		self::assertSame($provider->runs[0]['command'][3], $provider->runs[1]['cwd']);
		self::assertSame($provider->runs[1]['cwd'], $provider->runs[2]['cwd']);
		self::assertDirectoryDoesNotExist($provider->runs[1]['cwd']);
		self::assertTrue($service->list()[0]['downloaded']);

		$provider->ensure('3.3.5');
		self::assertCount(3, $provider->runs);
	}

	/** @dataProvider unsupportedComposerRecoveryProvider */
	public function testFetchDoesNotRetryOtherComposerFailures(array $config, bool $hasPlugin, string $error): void
	{
		$project = $this->project();
		$provider = new LegacyPluginSourceProvider($project);
		$provider->config = $config;
		$provider->hasPlugin = $hasPlugin;
		$provider->createError = $error;

		try
		{
			$provider->ensure('3.3.5');
			self::fail('Failed Composer command was accepted');
		}
		catch (\RuntimeException $e)
		{
			self::assertSame($error, $e->getMessage());
		}

		self::assertCount(1, $provider->runs);
		self::assertDirectoryDoesNotExist($provider->runs[0]['command'][3]);
		self::assertDirectoryDoesNotExist($project->sourcePath('3.3.5'));
	}

	public function unsupportedComposerRecoveryProvider(): array
	{
		return [
			'explicit plugin denial' => [['allow-plugins' => false], true, LegacyPluginSourceProvider::LEGACY_ERROR],
			'plugin absent from lock' => [[], false, LegacyPluginSourceProvider::LEGACY_ERROR],
			'unrelated failure' => [[], true, 'Composer download failed'],
		];
	}

	public function testFailedLegacyComposerRetryKeepsExistingCache(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.5');
		$path = $project->sourcePath('3.3.5');
		unlink($path . '/vendor/autoload.php');
		$provider = new LegacyPluginSourceProvider($project);
		$provider->failInstall = true;

		try
		{
			$provider->ensure('3.3.5');
			self::fail('Failed Composer retry was accepted');
		}
		catch (\RuntimeException $e)
		{
			self::assertSame('Composer install failed', $e->getMessage());
		}

		self::assertCount(3, $provider->runs);
		self::assertDirectoryDoesNotExist($provider->runs[2]['cwd']);
		self::assertFileExists($path . '/common.php');
		self::assertFileDoesNotExist($path . '/vendor/autoload.php');
	}

	public function testFetchComposerNormalizesLegacyPackageVersionsMetadata(): void
	{
		$project = $this->project();
		$provider = new CompatibilitySourceProvider($project);
		$path = $project->sourcePath('3.3.2');

		$provider->fetch([
			'type' => 'composer',
			'constraint' => '3.3.2',
			'path' => $path,
		]);

		self::assertSame([
			['name' => 'ocramius/proxy-manager', 'version' => '2.1.1'],
		], json_decode((string) file_get_contents($path . '/vendor/composer/installed.json'), true));
	}

	public function testFetchGitNormalizesPhpbbSubdirectoryAndRunsComposerInstall(): void
	{
		$project = $this->project();
		$provider = new TestSourceProvider($project);
		$path = $project->sourcePath('custom');

		$provider->fetch([
			'type' => 'git',
			'url' => 'https://github.com/phpbb/phpbb.git',
			'branch' => 'master',
			'version' => 'master',
			'path' => $path,
		]);

		self::assertFileExists($path . '/common.php');
		self::assertFileDoesNotExist($path . '/phpBB/common.php');
		self::assertSame('git', $provider->runs[0]['command'][0]);
		self::assertSame(['composer-bin', 'install', '--no-interaction', '--ignore-platform-reqs'], $provider->runs[1]['command']);
	}

	public function testFetchGitNormalizesLegacyPackageVersionsMetadata(): void
	{
		$project = $this->project();
		$provider = new CompatibilitySourceProvider($project);
		$path = $project->sourcePath('custom');

		$provider->fetch([
			'type' => 'git',
			'url' => 'https://github.com/phpbb/phpbb.git',
			'branch' => 'release-3.3.2',
			'version' => 'release-3.3.2',
			'path' => $path,
		]);

		self::assertSame([
			['name' => 'ocramius/proxy-manager', 'version' => '2.1.1'],
		], json_decode((string) file_get_contents($path . '/vendor/composer/installed.json'), true));
	}

	public function testEnsureNormalizesReusedComposerSource(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.2');
		$path = $project->sourcePath('3.3.2');
		$this->addLegacyComposerMetadata($path);

		(new TestSourceProvider($project))->ensure('3.3.2');

		self::assertSame([
			['name' => 'ocramius/proxy-manager', 'version' => '2.1.1'],
		], json_decode((string) file_get_contents($path . '/vendor/composer/installed.json'), true));
	}

	public function testEnsureLeavesGeneratedPackageVersionsMetadataUntouched(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.2');
		$path = $project->sourcePath('3.3.2');
		$this->addLegacyComposerMetadata($path, false);
		$installedPath = $path . '/vendor/composer/installed.json';
		$metadata = file_get_contents($installedPath);

		(new TestSourceProvider($project))->ensure('3.3.2');

		self::assertSame($metadata, file_get_contents($installedPath));
	}

	public function testEnsureRejectsUnsupportedFallbackMetadata(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.2');
		$path = $project->sourcePath('3.3.2');
		$this->addLegacyComposerMetadata($path);
		file_put_contents($path . '/vendor/composer/installed.json', '{}');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unsupported Composer metadata format');
		(new TestSourceProvider($project))->ensure('3.3.2');
	}

	public function testAddGitSourceAcceptsCloneUrlEndingInGit(): void
	{
		$project = $this->project();

		$source = (new TestSourceProvider($project))->add('topic/123', 'git', 'https://example.test/phpbb.git', true);

		self::assertSame('topic-123', $source['source_key']);
		self::assertSame('https://example.test/phpbb.git', $source['url']);
		self::assertSame('https://example.test/phpbb.git', $project->readJson('sources.json', [])['topic-123']['url']);
	}

	public function testFloatingComposerRefreshesWhenDetectedVersionIsUnchanged(): void
	{
		$project = $this->project();
		$provider = new RefreshingSourceProvider($project);

		$first = $provider->ensure('master');
		$second = $provider->ensure('master');

		self::assertSame('4.0.0-a3-dev', $first['source_key']);
		self::assertSame('4.0.0-a3-dev', $second['source_key']);
		self::assertSame('refresh-2', file_get_contents($second['path'] . '/refresh.txt'));
		self::assertCount(1, $project->readJson('sources.json', []));
	}

	public function testAddGitSourceRejectsNonCloneUrl(): void
	{
		$project = $this->project();

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('ending in .git');

		(new TestSourceProvider($project))->add('topic/123', 'git', 'https://example.test/phpbb/', true);
	}

	public function testAddGitSourceRejectsUrlCredentials(): void
	{
		$project = $this->project();

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('must not contain credentials');
		(new TestSourceProvider($project))->add('topic/123', 'git', 'https://token:secret@example.test/phpbb.git', true);
	}

	public function testRejectsSourceKeysThatDifferOnlyByCase(): void
	{
		$project = new Project($this->createTempProjectRoot());
		$project->init();
		$provider = new TestSourceProvider($project);
		$provider->add('Feature', 'git', 'https://example.test/phpbb.git', true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('different letter case');
		$provider->add('feature', 'git', 'https://example.test/phpbb.git', true);
	}

	public function testEnsureFloatingComposerReusesExistingResolvedSource(): void
	{
		$project = $this->project();
		$this->addDownloadedSource($project, '3.3.19');
		$provider = new TestSourceProvider($project);
		$provider->captures = [
			[
				'status' => 0,
				'output' => json_encode(['versions' => ['3.3.18', '3.3.19', 'dev-master']]),
			],
		];

		ob_start();
		$source = $provider->ensure('3.3');
		$output = ob_get_clean();

		self::assertSame('', $output);
		self::assertSame('3.3.19', $source['source_key']);
		self::assertSame('3.3.19', $source['constraint']);
	}

	public function testFloatingStableSelectorDownloadsNewResolvedVersion(): void
	{
		$project = $this->project();
		$provider = new AdvancingReleaseSourceProvider($project, ['3.3.18', '3.3.19']);

		$first = $provider->ensure('3.3');
		$second = $provider->ensure('3.3');

		self::assertSame('3.3.18', $first['source_key']);
		self::assertSame('3.3.19', $second['source_key']);
		self::assertSame(2, $provider->fetches);
		self::assertFileExists($project->sourcePath('3.3.18') . '/common.php');
		self::assertFileExists($project->sourcePath('3.3.19') . '/common.php');
	}

	public function phpRequirementProvider(): array
	{
		return [
			'default runtime satisfies lower minimum' => ['>=7.4', '8.2'],
			'default runtime satisfies caret minimum' => ['^8.1', '8.2'],
			'higher minimum bumps runtime' => ['>=8.2', '8.2'],
			'less-than constraint is ignored as minimum' => ['<8.0 || >=8.1', '8.2'],
			'not-equal constraint is ignored as minimum' => ['!=8.2 >=8.0', '8.2'],
			'malformed requirement keeps default' => ['dev-main', '8.2'],
		];
	}

	private function project(): Project
	{
		$project = new Project($this->createTempProjectRoot());
		$project->init();

		return $project;
	}

	private function addDownloadedSource(Project $project, string $key, string $phpRequirement = '>=7.4', array $overrides = [], ?string $phpbbVersion = null): void
	{
		$sourcePath = $project->sourcePath($key);
		mkdir($sourcePath . '/vendor', 0775, true);
		file_put_contents($sourcePath . '/vendor/autoload.php', '<?php');
		file_put_contents($sourcePath . '/common.php', '<?php');
		file_put_contents($sourcePath . '/composer.json', json_encode(['require' => ['php' => $phpRequirement]]));
		if ($phpbbVersion !== null)
		{
			mkdir($sourcePath . '/install', 0775, true);
			file_put_contents($sourcePath . '/install/phpbbcli.php', "<?php\ndefine('PHPBB_VERSION', '$phpbbVersion');\n");
		}
		$sources = $project->readJson('sources.json', []);
		$sources[$key] = $overrides + [
			'version' => $key,
			'source_key' => $key,
			'constraint' => $key,
			'branch' => '3.3',
			'phpbb_branch' => '3.3',
			'php' => '8.2',
			'status' => 'supported',
			'type' => 'composer',
			'package' => 'phpbb/phpbb',
			'url' => null,
			'path' => $sourcePath,
		];
		$project->writeJson('sources.json', $sources);
	}

	private function addLegacyComposerMetadata(string $path, bool $fallback = true): void
	{
		$versionsDirectory = $path . '/vendor/ocramius/package-versions/src/PackageVersions';
		$composerDirectory = $path . '/vendor/composer';
		mkdir($versionsDirectory, 0775, true);
		mkdir($composerDirectory, 0775, true);
		$versions = $fallback ? '[]' : "['phpbb/phpbb' => '3.3.2']";
		file_put_contents($versionsDirectory . '/Versions.php', "<?php final class Versions { const VERSIONS = $versions; }");
		file_put_contents($composerDirectory . '/installed.json', json_encode([
			'packages' => [
				['name' => 'ocramius/proxy-manager', 'version' => '2.1.1'],
			],
			'dev' => true,
		]));
	}
}

class TestSourceProvider extends SourceProvider
{
	public array $runs = [];
	public array $captures = [];

	protected function composerCommand(array $arguments): array
	{
		return array_merge(['composer-bin'], $arguments);
	}

	protected function run(array $command, string $cwd, bool $includeStreamedDiagnostics = false): void
	{
		$this->runs[] = ['command' => $command, 'cwd' => $cwd];
		if (($command[1] ?? '') === 'create-project')
		{
			$target = $command[3];
			mkdir($target . '/vendor', 0775, true);
			file_put_contents($target . '/common.php', '<?php');
			file_put_contents($target . '/vendor/autoload.php', '<?php');
		}
		if (($command[0] ?? '') === 'git')
		{
			$target = end($command);
			mkdir($target . '/phpBB', 0775, true);
			file_put_contents($target . '/phpBB/common.php', '<?php');
			file_put_contents($target . '/phpBB/composer.json', '{}');
			file_put_contents($target . '/README.md', 'repository root file');
		}
	}

	protected function capture(array $command, string $cwd): array
	{
		return array_shift($this->captures) ?: ['status' => 1, 'output' => ''];
	}
}

class LegacyPluginSourceProvider extends TestSourceProvider
{
	public const LEGACY_ERROR = "Your composer.lock was generated before\n  the allow-plugins security feature was introduced";

	public array $config = [];
	public bool $hasPlugin = true;
	public string $createError = self::LEGACY_ERROR;
	public bool $failInstall = false;
	public string $lock;

	protected function run(array $command, string $cwd, bool $includeStreamedDiagnostics = false): void
	{
		$this->runs[] = ['command' => $command, 'cwd' => $cwd];
		if ($command[1] === 'create-project')
		{
			$target = $command[3];
			mkdir($target, 0775, true);
			file_put_contents($target . '/common.php', '<?php');
			file_put_contents($target . '/composer.json', json_encode(['name' => 'phpbb/phpbb', 'config' => (object) $this->config]));
			$packages = $this->hasPlugin ? [['name' => 'composer/package-versions-deprecated', 'type' => 'composer-plugin']] : [];
			$this->lock = json_encode(['packages' => $packages]);
			file_put_contents($target . '/composer.lock', $this->lock);
			throw new \RuntimeException($this->createError);
		}
		if ($command[1] === 'install')
		{
			if ($this->failInstall)
			{
				throw new \RuntimeException('Composer install failed');
			}
			mkdir($cwd . '/vendor', 0775, true);
			file_put_contents($cwd . '/vendor/autoload.php', '<?php');
		}
	}
}

class CompatibilitySourceProvider extends TestSourceProvider
{
	protected function run(array $command, string $cwd, bool $includeStreamedDiagnostics = false): void
	{
		parent::run($command, $cwd, $includeStreamedDiagnostics);
		if (($command[1] ?? '') === 'create-project')
		{
			$this->addLegacyComposerMetadata($command[3]);
		}
		else if (($command[1] ?? '') === 'install')
		{
			$this->addLegacyComposerMetadata($cwd);
		}
	}

	private function addLegacyComposerMetadata(string $path): void
	{
		$versionsDirectory = $path . '/vendor/ocramius/package-versions/src/PackageVersions';
		$composerDirectory = $path . '/vendor/composer';
		if (!is_dir($versionsDirectory))
		{
			mkdir($versionsDirectory, 0775, true);
		}
		if (!is_dir($composerDirectory))
		{
			mkdir($composerDirectory, 0775, true);
		}
		file_put_contents($versionsDirectory . '/Versions.php', '<?php final class Versions { const VERSIONS = []; }');
		file_put_contents($composerDirectory . '/installed.json', json_encode([
			'packages' => [
				['name' => 'ocramius/proxy-manager', 'version' => '2.1.1'],
			],
			'dev' => true,
		]));
	}
}

class RefreshingSourceProvider extends SourceProvider
{
	private int $refresh = 0;

	public function fetch(array $source): void
	{
		$this->refresh++;
		mkdir($source['path'] . '/install', 0775, true);
		mkdir($source['path'] . '/vendor', 0775, true);
		file_put_contents($source['path'] . '/vendor/autoload.php', '<?php');
		file_put_contents($source['path'] . '/common.php', '<?php');
		file_put_contents($source['path'] . '/composer.json', json_encode(['require' => ['php' => '^8.2']]));
		file_put_contents($source['path'] . '/install/phpbbcli.php', "<?php\ndefine('PHPBB_VERSION', '4.0.0-a3-dev');\n");
		file_put_contents($source['path'] . '/refresh.txt', 'refresh-' . $this->refresh);
	}
}

class AdvancingReleaseSourceProvider extends SourceProvider
{
	private array $versions;
	public int $fetches = 0;

	public function __construct(Project $project, array $versions)
	{
		parent::__construct($project);
		$this->versions = $versions;
	}

	protected function latestComposerVersion(string $constraint): ?string
	{
		return array_shift($this->versions);
	}

	public function fetch(array $source): void
	{
		$this->fetches++;
		$version = $source['constraint'];
		mkdir($source['path'] . '/install', 0775, true);
		mkdir($source['path'] . '/vendor', 0775, true);
		file_put_contents($source['path'] . '/vendor/autoload.php', '<?php');
		file_put_contents($source['path'] . '/common.php', '<?php');
		file_put_contents($source['path'] . '/composer.json', json_encode(['require' => ['php' => '^8.1']]));
		file_put_contents($source['path'] . '/install/phpbbcli.php', "<?php\ndefine('PHPBB_VERSION', '$version');\n");
	}
}
