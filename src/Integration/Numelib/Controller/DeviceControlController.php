<?php

declare(strict_types=1);

namespace App\Integration\Numelib\Controller;

use App\Entity\Command;
use App\Integration\Numelib\Exception\PortalBridgeAccessException;
use App\Integration\Numelib\Service\PortalBridgeResponse;
use App\Integration\Numelib\Service\PortalBridgeUserResolver;
use App\Repository\AccessDeviceRepository;
use App\Service\Commands\DeviceCommandException;
use App\Service\Commands\DeviceUnlockManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Contrôle distant optionnel Numelib : aucun accès direct à /admin ou /api/device. */
#[Route('/api/portal-bridge/solaccess/devices/{deviceId<\d+>}', name: 'portal_bridge_solaccess_device_control_')]
final class DeviceControlController
{
    public function __construct(
        private readonly PortalBridgeUserResolver $users,
        private readonly AccessDeviceRepository $devices,
        private readonly EntityManagerInterface $em,
        private readonly DeviceUnlockManager $unlock,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    public function status(Request $request, int $deviceId): JsonResponse
    {
        try {
            $user = $this->users->resolve($request);
            $device = $this->devices->findOneForUser($deviceId, $user);
            if ($device === null) {
                throw new PortalBridgeAccessException('device_not_found', 404);
            }

            // Suivi facultatif de la commande précise reçue lors du POST unlock.
            // Pas de liste globale des commandes des autres comptes.
            $query = $request->query->all();
            if (array_diff(array_keys($query), ['commandId']) !== []) {
                throw new PortalBridgeAccessException('invalid_query', 400);
            }
            $command = null;
            if (array_key_exists('commandId', $query)) {
                $raw = $query['commandId'];
                if (!is_string($raw) || preg_match('/\A[1-9][0-9]{0,17}\z/D', $raw) !== 1) {
                    throw new PortalBridgeAccessException('invalid_query', 400);
                }
                $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new PortalBridgeAccessException('invalid_query', 400);
                }
                $command = $this->em->getRepository(Command::class)->findOneBy([
                    'id' => $id,
                    'accessDevice' => $device,
                ]);
                if ($command === null) {
                    throw new PortalBridgeAccessException('command_not_found', 404);
                }
            }

            return PortalBridgeResponse::json([
                'deviceId' => $device->getId(),
                'deviceEnabled' => $device->isEnabled(),
                'lockEnabled' => $device->getLock()?->isEnabled(),
                'lockState' => $device->getLockState()?->value,
                'lastStatusAt' => $device->getLastStatusAt()?->format(\DateTimeInterface::ATOM),
                'lastSeenAt' => $device->getLastSeenAt()?->format(\DateTimeInterface::ATOM),
                'serverTime' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'command' => $command === null ? null : $this->commandView($command),
            ]);
        } catch (PortalBridgeAccessException $e) {
            return PortalBridgeResponse::json($e->toPublicPayload(), $e->getHttpStatus());
        }
    }

    #[Route('/unlock', name: 'unlock', methods: ['POST'])]
    public function unlock(Request $request, int $deviceId): JsonResponse
    {
        try {
            $user = $this->users->resolve($request, write: true);

            // Payload vide et strict : aucune option arbitraire de commande ESP32.
            $type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
            if ($type !== 'application/json' || strlen($request->getContent()) > 128) {
                throw new PortalBridgeAccessException('invalid_json', 400);
            }
            try {
                $payload = json_decode($request->getContent(), false, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new PortalBridgeAccessException('invalid_json', 400);
            }
            if (!$payload instanceof \stdClass || (array) $payload !== []) {
                throw new PortalBridgeAccessException('invalid_json', 400);
            }

            $command = $this->unlock->issueForUser($user, $deviceId);
            $this->logger->notice('Numelib device unlock requested', [
                'solaccess_user_id' => $user->getId(),
                'device_id' => $deviceId,
                'command_id' => $command->getId(),
            ]);

            return PortalBridgeResponse::json([
                'deviceId' => $deviceId,
                'command' => $this->commandView($command),
            ], Response::HTTP_ACCEPTED);
        } catch (PortalBridgeAccessException $e) {
            return PortalBridgeResponse::json($e->toPublicPayload(), $e->getHttpStatus());
        } catch (DeviceCommandException $e) {
            return PortalBridgeResponse::json(['error' => $e->getPublicCode()], $e->getHttpStatus());
        }
    }

    /** @return array<string, int|string|null> */
    private function commandView(Command $command): array
    {
        $issuedAt = $command->getIssuedAt();
        return [
            'id' => $command->getId(),
            'status' => $command->getStatus()->value,
            'issuedAt' => $issuedAt?->format(\DateTimeInterface::ATOM),
            'deadlineAt' => $issuedAt?->modify('+'.Command::TIMEOUT_INTERVAL_IN_SECONDS.' seconds')
                ->format(\DateTimeInterface::ATOM),
            'processedAt' => $command->getProcessedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
