<?php

declare(strict_types=1);

namespace App\Integration\Numelib\Controller;

use App\Integration\Numelib\Exception\PortalBridgeAccessException;
use App\Integration\Numelib\Service\PortalAccessLogReader;
use App\Integration\Numelib\Service\PortalBridgeResponse;
use App\Integration\Numelib\Service\PortalBridgeUserResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Lecture uniquement des evenements des serrures du compte associe a Numelib. */
#[Route('/api/portal-bridge/solaccess/logs', name: 'portal_bridge_solaccess_logs_')]
final class AccessLogController
{
    public function __construct(
        private readonly PortalBridgeUserResolver $users,
        private readonly PortalAccessLogReader $logs,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        try {
            // Secret de lecture uniquement, association active et User actif.
            $user = $this->users->resolve($request);

            $params = $request->query->all();
            foreach (array_keys($params) as $key) {
                if (!in_array($key, ['deviceId', 'beforeId', 'limit'], true)) {
                    throw new PortalBridgeAccessException('invalid_query', 400);
                }
            }

            $deviceId = $this->positiveInt($params['deviceId'] ?? null);
            $beforeId = $this->positiveInt($params['beforeId'] ?? null);
            $limit = $this->positiveInt($params['limit'] ?? null) ?? 50;
            if ($limit > 100) {
                throw new PortalBridgeAccessException('invalid_query', 400);
            }

            return PortalBridgeResponse::json($this->logs->forUser($user, $deviceId, $limit, $beforeId));
        } catch (PortalBridgeAccessException $e) {
            return PortalBridgeResponse::json($e->toPublicPayload(), $e->getHttpStatus());
        }
    }

    private function positiveInt(mixed $input): ?int
    {
        if ($input === null) {
            return null;
        }
        if (!is_string($input) || preg_match('/\A[1-9][0-9]{0,17}\z/D', $input) !== 1) {
            throw new PortalBridgeAccessException('invalid_query', 400);
        }
        $parsed = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false) {
            throw new PortalBridgeAccessException('invalid_query', 400);
        }
        return $parsed;
    }
}
