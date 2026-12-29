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

namespace App\Controller;

use App\HealthCheck\MetadataDirCheck;
use App\HealthCheck\RedisHealthCheck;
use Laminas\Diagnostics\Check\DiskFree;
use Laminas\Diagnostics\Check\DiskUsage;
use Laminas\Diagnostics\Check\PDOCheck;
use Laminas\Diagnostics\Result\Collection;
use Laminas\Diagnostics\Result\ResultInterface;
use Laminas\Diagnostics\Runner\Runner;
use Predis\Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class HealthCheckController
{
    private LoggerInterface $logger;
    private Client $redisClient;
    /** @var AwsMetadata */
    private array $awsMeta;
    private string $dbUrl;

    /**
     * @phpstan-param AwsMetadata $awsMetadata
     */
    public function __construct(LoggerInterface $logger, Client $redis, array $awsMetadata, string $dbUrl)
    {
        $this->logger = $logger;
        $this->redisClient = $redis;
        $this->awsMeta = $awsMetadata;
        $this->dbUrl = $dbUrl;
    }

    #[Route(path: '/_aws_lb_check', name: 'health_check', methods: ['GET'])]
    public function healthCheckAction(Request $req): Response
    {
        if ($req->headers->get('X-Forwarded-For') || !str_starts_with($req->getClientIp() ?? '', '10.')) {
            throw new NotFoundHttpException();
        }

        $runner = new Runner();

        $dbhost = (string) parse_url($this->dbUrl, \PHP_URL_HOST);
        $dbname = trim((string) parse_url($this->dbUrl, \PHP_URL_PATH), '/');
        $dbuser = (string) parse_url($this->dbUrl, \PHP_URL_USER);
        $dbpass = (string) parse_url($this->dbUrl, \PHP_URL_PASS);
        $dbport = (string) parse_url($this->dbUrl, \PHP_URL_PORT);
        if ($dbport === '') {
            $dbport = '3306';
        }

        if (isset($this->awsMeta['ec2_node'])) {
            $machineName = $this->awsMeta['ec2_node'].' in '.$this->awsMeta['region'];
        } else {
            $machineName = 'dev';
        }

        $runner->addCheck(new DiskUsage(80, 90, '/'));
        $runner->addCheck(new DiskFree(100 * 1024 * 1024, '/tmp'));
        $runner->addCheck(new PDOCheck('mysql:dbname='.$dbname.';host='.$dbhost.';port='.$dbport, $dbuser, $dbpass));
        $runner->addCheck(new RedisHealthCheck($this->redisClient));
        $runner->addCheck(new MetadataDirCheck($this->awsMeta));

        $results = $runner->run();

        if (!$results->getFailureCount()) {
            if ($results->getWarningCount()) {
                $this->logResults($results, 'Warning on '.$machineName);
            }

            return new Response('OK', Response::HTTP_ACCEPTED);
        }

        $this->logResults($results, 'FAILURE on '.$machineName);

        return new Response('ERRORS', Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function logResults(Collection $results, string $msg): void
    {
        $this->logger->critical('Health Check '.$msg, array_map(static function ($checker) use ($results): array {
            /** @var ResultInterface $result */
            $result = $results[$checker];

            return [
                'checker' => $checker::class,
                'message' => $result->getMessage(),
                'details' => $result->getData(),
                'result' => strtoupper(str_replace('ZendDiagnostics\\Result\\', '', $result::class)),
            ];
        }, iterator_to_array($results)));
    }
}
