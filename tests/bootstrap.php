<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
use Composer\Util\Platform;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\ErrorHandler\ErrorHandler;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    new Dotenv()->bootEnv(dirname(__DIR__).'/.env');
}

// ParaTest workers get a numeric TEST_TOKEN: give each its own pair of Redis databases (the DB
// name gets the token as a suffix through doctrine.yaml)
$testToken = getenv('TEST_TOKEN');
if (is_string($testToken) && ctype_digit($testToken)) {
    if ((int) $testToken > 5) {
        throw new RuntimeException('Redis has 16 databases, run at most 5 ParaTest workers.');
    }
    foreach (['REDIS_URL' => 2, 'REDIS_CACHE_URL' => 3] as $name => $offset) {
        $url = preg_replace('{/\d+$}', '', $_SERVER[$name]).'/'.(2 * (int) $testToken + $offset);
        putenv($name.'='.$url);
        $_SERVER[$name] = $_ENV[$name] = $url;
    }
}

// Without debug the container is not rebuilt when code changes, so start each run from a cold cache
if (!$_SERVER['APP_DEBUG']) {
    executeCommand('rm -rf '.escapeshellarg(dirname(__DIR__).'/var/cache/test'.($testToken ?: '')));
}

// hack for PHPUnit 11, see https://github.com/symfony/symfony/issues/53812
set_exception_handler([new ErrorHandler(), 'handleException']);

if ($_SERVER['APP_DEBUG']) {
    umask(0o000);
}

/**
 * Executes a given command.
 *
 * @param string $command a command to execute
 *
 * @throws Exception when the return code is not 0
 */
function executeCommand(string $command, bool $errorHandling = true): void
{
    $output = [];

    $returnCode = null;

    exec($command, $output, $returnCode);

    if ($errorHandling && $returnCode !== 0) {
        throw new Exception(sprintf('Error executing command "%s", return code was "%s".', $command, $returnCode));
    }
}

if (!getenv('QUICK')) {
    prepareTestDatabase($testToken ?: '');
}

/**
 * Rebuilding the schema is slow DDL, so only do it when the mappings or migrations changed, and
 * otherwise just empty the tables.
 */
function prepareTestDatabase(string $testToken): void
{
    $kernel = new App\Kernel('test', (bool) $_SERVER['APP_DEBUG']);
    $kernel->boot();
    $em = $kernel->getContainer()->get('doctrine')->getManager();
    assert($em instanceof Doctrine\ORM\EntityManagerInterface);
    $conn = $em->getConnection();

    $createSql = new Doctrine\ORM\Tools\SchemaTool($em)->getCreateSchemaSql($em->getMetadataFactory()->getAllMetadata());
    $schemaHash = sha1(implode(";\n", $createSql).implode(',', array_map('basename', glob(dirname(__DIR__).'/migrations/*.php') ?: [])));
    $hashFile = dirname(__DIR__).'/var/test-schema'.$testToken.'.sha1';
    $tables = array_filter(array_map(static fn (string $sql): ?string => preg_match('{^CREATE TABLE (\w+)}', $sql, $m) ? $m[1] : null, $createSql));

    try {
        $reusable = @file_get_contents($hashFile) === $schemaHash && $conn->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions') > 0;
    } catch (Doctrine\DBAL\Exception) {
        $reusable = false;
    }

    if ($reusable) {
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $conn->executeStatement('DELETE FROM '.$conn->quoteSingleIdentifier($table));
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    } else {
        echo 'Creating the test database schema, prefix the test command with QUICK=1 to skip resetting the database.'.\PHP_EOL;
        @unlink($hashFile);
        foreach ([
            'doctrine:database:drop --force',
            'doctrine:database:create',
            'doctrine:schema:create',
            'doctrine:migrations:sync-metadata-storage',
            'doctrine:migrations:version --add --all -n',
        ] as $command) {
            executeCommand('php ./bin/console '.$command.' --env=test --no-debug -q', $command !== 'doctrine:database:drop --force');
        }
        file_put_contents($hashFile, $schemaHash);
    }

    $kernel->shutdown();
    executeCommand('php ./bin/console redis:query flushdb --env=test --no-debug -n -q');
}

Platform::putEnv('PACKAGIST_TESTS_ARE_RUNNING', '1');
