<?php

declare(strict_types=1);

namespace App\Integration\Numelib\Service;

use App\Entity\AccessDevice;
use App\Entity\AccessLog;
use App\Entity\User;
use App\Integration\Numelib\Exception\PortalBridgeAccessException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Projection de lecture des journaux pour le portail Numelib uniquement.
 * Ne jamais serialiser l'entite AccessLog ni son rawPayload : ce dernier
 * provient directement de l'ESP32 et peut contenir des identifiants sensibles.
 *
 * Le filtre de propriete suit toujours log -> lock -> device -> user.
 * Ni contactIdentifier ni credentialIdentifier ne font autorite pour l'acces.
 */
final class PortalAccessLogReader
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 100;

    /** Codes explicitement publics : tout autre texte fourni par l'ESP32 est masque. */
    private const PUBLIC_TYPES = ['unlock', 'lock', 'access', 'open', 'close', 'status'];
    private const PUBLIC_SOURCES = ['keypad', 'nfc', 'rfid', 'button', 'manual', 'remote', 'api'];
    private const PUBLIC_REASONS = ['BUTTON_OK', 'CLOUD_UNLOCK', 'BADGE_UNKNOWN', 'PIN_INVALID', 'CLOUD_LOCK', 'PIN_OK', 'BADGE_OK'];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Pagination sur l'ordre d'insertion (id decroissant), stable meme si
     * un ESP32 remonte avec retard des evenements anciens (occurredAt).
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{hasMore: bool, nextBeforeId: ?int}}
     */
    public function forUser(
        User $user,
        ?int $deviceId = null,
        int $limit = self::DEFAULT_LIMIT,
        ?int $beforeId = null,
    ): array {
        if ($limit < 1 || $limit > self::MAX_LIMIT || ($beforeId !== null && $beforeId < 1)) {
            throw new \InvalidArgumentException('Invalid pagination');
        }

        if ($deviceId !== null) {
            // Refuser aussi les IDs d'un autre compte plutot que d'exposer
            // indirectement l'existence de son equipement.
            if ($deviceId < 1 || $this->em->getRepository(AccessDevice::class)->findOneBy([
                'id' => $deviceId,
                'user' => $user,
            ]) === null) {
                throw new PortalBridgeAccessException('resource_not_found', 404);
            }
        }

        $query = $this->em->createQueryBuilder()
            ->select('log', 'lock', 'device', 'contact')
            ->from(AccessLog::class, 'log')
            ->innerJoin('log.lock', 'lock')
            ->innerJoin('lock.device', 'device')
            ->leftJoin('log.contactIdentifier', 'contact')
            ->andWhere('device.user = :user')
            ->setParameter('user', $user)
            ->orderBy('log.id', 'DESC')
            ->setMaxResults($limit + 1);

        if ($deviceId !== null) {
            $query->andWhere('device.id = :deviceId')
                ->setParameter('deviceId', $deviceId);
        }
        if ($beforeId !== null) {
            $query->andWhere('log.id < :beforeId')
                ->setParameter('beforeId', $beforeId);
        }

        /** @var list<AccessLog> $logs */
        $logs = $query->getQuery()->getResult();
        $hasMore = count($logs) > $limit;
        if ($hasMore) {
            $logs = array_slice($logs, 0, $limit);
        }

        $items = array_map(fn (AccessLog $log): array => $this->project($log, $user), $logs);
        $lastLog = $logs !== [] ? $logs[array_key_last($logs)] : null;

        return [
            'items' => $items,
            'pagination' => [
                'hasMore' => $hasMore,
                'nextBeforeId' => $hasMore ? $lastLog?->getId() : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function project(AccessLog $log, User $user): array
    {
        $lock = $log->getLock();
        $device = $lock?->getDevice();
        // Le WHERE SQL garantit deja la propriete de l'equipement.
        $contact = $log->getContactIdentifier();
        $ownedContact = $contact !== null && $contact->getManager()?->getId() === $user->getId()
            ? $contact : null;

        $contactName = $ownedContact === null ? null : trim(
            ($ownedContact->getFirstname() ?? '') . ' ' . ($ownedContact->getLastname() ?? '')
        );

        return [
            'id' => $log->getId(),
            'occurredAt' => $log->getOccurredAt()?->format(\DateTimeInterface::ATOM),
            'deviceId' => $device?->getId(),
            'deviceName' => $device?->getName(),
            'lockId' => $lock?->getId(),
            'lockName' => $lock?->getName(),
            'type' => $this->publicCode($log->getType(), self::PUBLIC_TYPES, 'unknown'),
            'source' => $this->publicCode($log->getSource(), self::PUBLIC_SOURCES, 'unknown'),
            'success' => $log->isSuccess(),
            'reason' => $this->publicCode($log->getReason(), self::PUBLIC_REASONS, null),
            'contactId' => $ownedContact?->getId(),
            'contactName' => $contactName !== '' ? $contactName : null,
        ];
    }

    /** @param list<string> $allowlist */
    private function publicCode(
        ?string $value,
        array $allowlist,
        ?string $fallback
    ): ?string {
        if (in_array($value, $allowlist, true)) {
            return $value;
        }

        // BADGE_UNKNOWN peut être suivi de l'UID du badge.
        // On reconnaît le motif sans exposer l'UID.
        if (
            in_array('BADGE_UNKNOWN', $allowlist, true)
            && $value !== null
            && preg_match('/\ABADGE_UNKNOWN:[0-9]+\z/', $value) === 1
        ) {
            return 'BADGE_UNKNOWN';
        }

        return $fallback;
    }
}
