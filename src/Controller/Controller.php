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

use App\Entity\Package;
use App\Model\DownloadManager;
use App\Model\FavoriteManager;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Predis\PredisException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
abstract class Controller extends AbstractController
{
    use DoctrineTrait;

    protected ManagerRegistry $doctrine;
    protected UriSigner $uriSigner;

    #[Required]
    public function setDeps(ManagerRegistry $doctrine, UriSigner $uriSigner): void
    {
        $this->doctrine = $doctrine;
        $this->uriSigner = $uriSigner;
    }

    protected function resolveSignedReturnUrl(Request $request, string $defaultRoute, string $queryParameter = 'return_to'): string
    {
        $returnUrl = $request->query->getString($queryParameter);

        if ($returnUrl === '') {
            return $this->uriSigner->sign($this->generateUrl($defaultRoute));
        }

        if (!$this->uriSigner->check($returnUrl)) {
            throw $this->createAccessDeniedException();
        }

        return $returnUrl;
    }

    /**
     * @param array<Package|array{id: int}> $packages
     *
     * @return array{downloads: array<int, int>, favers: array<int, int>}
     */
    protected function getPackagesMetadata(FavoriteManager $favMgr, DownloadManager $dlMgr, iterable $packages): array
    {
        $downloads = [];
        $favorites = [];

        try {
            $ids = $entities = [];

            $search = false;
            foreach ($packages as $package) {
                if ($package instanceof Package) {
                    $ids[] = $package->getId();
                    $entities[] = $package;
                } elseif (\is_array($package)) {
                    $ids[] = $package['id'];
                    // fetch all in one query if we do not have objects
                    $search = true;
                } else {
                    throw new \LogicException('Got invalid package entity');
                }
            }

            $downloads = $dlMgr->getPackagesDownloads($ids);
            if ($search) {
                $favorites = $favMgr->getFaverCounts($ids);
            } else {
                // the github stars are already on the objects, no need to query them again
                $favorites = $favMgr->getFaverCountsForPackages($entities);
            }
        } catch (PredisException $e) {
        }

        return ['downloads' => $downloads, 'favers' => $favorites];
    }

    protected function blockAbusers(Request $req): ?JsonResponse
    {
        if (str_contains((string) $req->headers->get('User-Agent'), 'Bytespider; spider-feedback@bytedance.com')) {
            return new JsonResponse('Please respect noindex/nofollow meta tags, and email contact@packagist.org to get unblocked once this is resolved', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => 31536000]);
        }

        if (str_contains((string) $req->headers->get('User-Agent'), 'laravel-toolbox.com API client')) {
            return new JsonResponse('Please stop crawling dependants data every 20minutes for no reason. Email contact@packagist.org to explain and get unblocked', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => 31536000]);
        }

        if ($req->getClientIp() === '18.190.1.42') {
            return new JsonResponse('Please use the updatedSince flag to fetch new security advisories, and email contact@packagist.org to get unblocked once this is resolved', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => 31536000]);
        }

        $abusers = [
            '193.13.144.72',
            '185.167.99.27',
            '82.77.112.123',
            '14.116.239.33', '14.116.239.34', '14.116.239.35', '14.116.239.36', '14.116.239.37',
            '14.22.11.161', '14.22.11.162', '14.22.11.163', '14.22.11.164', '14.22.11.165',
            '216.251.130.74',
            '212.107.30.81', '35.89.149.248',
            '82.180.155.159',
            '212.107.30.81',
            '107.158.141.2',
            '2a02:4780:d:5838::1',
            '82.180.155.159',
        ];
        if (\in_array($req->getClientIp(), $abusers, true)) {
            return new JsonResponse('Please use a proper user-agent with contact information or get in touch before abusing the API', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => 31536000]);
        }

        return null;
    }
}
