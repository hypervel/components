<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Http\Controllers;

use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Oidc\ProviderMetadata;
use Hypervel\Passport\ServerFactory;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function rtrim;

class DiscoveryController
{
    /**
     * Publish provider metadata with the current server's cache policy.
     */
    public function __construct(protected ProviderMetadata $metadata, protected ServerFactory $servers)
    {
    }

    /**
     * Publish one canonical document using Passport's key-publication cache budget.
     */
    public function __invoke(Request $request): JsonResponse
    {
        // OIDC appends discovery to the issuer path, including a trusted proxy's application prefix.
        if ($request->getUriForPath(rtrim($request->getPathInfo(), '/')) !== $this->metadata->discoveryUrl()) {
            throw new NotFoundHttpException;
        }

        return (new JsonResponse($this->metadata->toArray()))->setCache([
            'public' => true,
            'max_age' => $this->servers->settings()->metadataCacheLifetime,
            'must_revalidate' => true,
        ]);
    }
}
