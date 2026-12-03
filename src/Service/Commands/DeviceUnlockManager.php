<?php

declare(strict_types=1);

namespace App\Service\Commands;

use App\Config\CommandStatus;
use App\Entity\AccessDevice;
use App\Entity\Command;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Émission unique d'une commande unlock, commune au back-office et au Bridge.
 *
 * L'ESP32 consulte pendingCommand via /api/device/config. Le statut processed
 * indique aujourd'hui une remontée /api/device/status, pas une preuve
 * d'ouverture physique. Aucun appel réseau n'est effectué ici.
 */
final class DeviceUnlockManager
{
    public const COOLDOWN_SECONDS = 30;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Contrôle de propriété serveur : utilisateur issu de l'association Numelib. */
    public function issueForUser(User $user, int $deviceId): Command
    {
        return $this->issue($deviceId, $user);
    }

    /** Réservé au contrôleur EasyAdmin protégé par ROLE_ADMIN. */
    public function issueForAdmin(AccessDevice $device): Command
    {
        $id = $device->getId();
        if ($id === null) {
            throw new DeviceCommandException('device_not_found', 404);
        }

        return $this->issue($id, null);
    }

    private function issue(int $deviceId, ?User $owner): Command
    {
        // Le verrou SQL sérialise les demandes concurrentes sur le même ESP32.
        // wrapInTransaction effectue le flush et le commit ou un rollback.
        return $this->em->wrapInTransaction(function () use ($deviceId, $owner): Command {
            $device = $this->em->createQueryBuilder()
                ->select('device')
                ->from(AccessDevice::class, 'device')
                ->where('device.id = :id')
                ->setParameter('id', $deviceId)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();

            if (!$device instanceof AccessDevice
                || ($owner !== null && $device->getUser()?->getId() !== $owner->getId())
            ) {
                throw new DeviceCommandException('device_not_found', 404);
            }
            if ($device->isEnabled() !== true || $device->getLock()?->isEnabled() !== true) {
                throw new DeviceCommandException('device_unavailable', 409);
            }

            $now = new \DateTimeImmutable();
            /** @var Command|null $last */
            $last = $this->em->getRepository(Command::class)->findOneBy(
                ['accessDevice' => $device],
                ['issuedAt' => 'DESC', 'id' => 'DESC'],
            );
            if ($last !== null && $last->getIssuedAt() !== null
                && $last->getIssuedAt()->getTimestamp() > $now->getTimestamp() - self::COOLDOWN_SECONDS
            ) {
                if ($last->getStatus() === CommandStatus::IN_PROGRESS) {
                    throw new DeviceCommandException('command_in_progress', 409);
                }
                throw new DeviceCommandException('unlock_cooldown', 429);
            }

            $command = (new Command())
                ->setAccessDevice($device)
                ->setIssuedAt($now);
            $this->em->persist($command);

            return $command;
        });
    }
}
