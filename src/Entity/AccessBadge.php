<?php

namespace App\Entity;

use App\Repository\AccessBadgeRepository;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Timestampable\Traits\TimestampableEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: AccessBadgeRepository::class)]
class AccessBadge
{
    use TimestampableEntity;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: "badges", targetEntity: Lock::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: "CASCADE")]
    private ?Lock $lock = null;

    #[ORM\Column(length: 255)]
    private string $uid;

    #[ORM\ManyToOne(inversedBy: "accessBadges")]
    private ?User $user = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $enablingAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $disablingAt = null;

    #[ORM\ManyToOne(inversedBy: "accessBadges", cascade: ["persist"])]
    #[ORM\JoinColumn(nullable: true)]
    private ?Contact $contact = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function __toString(): string
    {
        return $this->contact?->__toString() ?? "";
    }

    #[Assert\Callback]
    public function validate(
        ExecutionContextInterface $context,
        mixed $payload,
    ): void {
        if (
            $this->enablingAt !== null &&
            $this->disablingAt !== null &&
            $this->enablingAt > $this->disablingAt
        ) {
            $context
                ->buildViolation("access_badge.enabled_after_disabled")
                ->atPath("enablingAt")
                ->addViolation();
        }
    }

    public function isEnabled(): bool
    {
        $now = new \DateTimeImmutable();

        if (
            $this->enablingAt !== null &&
            $this->disablingAt === null &&
            $now > $this->enablingAt
        ) {
            return true;
        }

        // Technically not necessary but good for clarity
        if (
            $this->enablingAt === null &&
            $this->disablingAt !== null &&
            $now > $this->disablingAt
        ) {
            return false;
        }

        if ($this->enablingAt !== null && $this->disablingAt !== null) {
            return $now > $this->enablingAt && $now < $this->disablingAt;
        }

        return false;
    }

    public function getUid(): ?string
    {
        return $this->uid;
    }

    public function setUid(string $uid): static
    {
        $this->uid = $this->normalizeUid($uid);

        return $this;
    }

    public function getLock(): ?Lock
    {
        return $this->lock;
    }

    public function setLock(?Lock $lock): static
    {
        $this->lock = $lock;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getEnablingAt(): ?\DateTimeImmutable
    {
        return $this->enablingAt;
    }

    public function setEnablingAt(?\DateTimeImmutable $enablingAt): static
    {
        $this->enablingAt = $enablingAt;

        return $this;
    }

    public function getDisablingAt(): ?\DateTimeImmutable
    {
        return $this->disablingAt;
    }

    public function setDisablingAt(?\DateTimeImmutable $disablingAt): static
    {
        $this->disablingAt = $disablingAt;

        return $this;
    }

    public function getContact(): ?Contact
    {
        return $this->contact;
    }

    public function setContact(?Contact $contact): static
    {
        $this->contact = $contact;

        return $this;
    }

        /**
     * Normalise un UID numérique sans conversion
     * en float ni dépendance externe.
     */
    private function normalizeUid(string $uid): string
    {
        if (preg_match('/\A[0-9]+\z/', $uid)) {
            return ltrim($uid, '0') ?: '0';
        }

        if (preg_match('/\A(?:[0-9a-f]{2}:)+[0-9a-f]{2}\z/i', $uid)) {
            $hex = str_replace(':', '', $uid);
        } elseif (preg_match('/\A0x[0-9a-f]+\z/i', $uid)) {
            $hex = substr($uid, 2);
        } elseif (preg_match('/\A[0-9a-f]+\z/i', $uid)) {
            $hex = $uid;
        } else {
            throw new \InvalidArgumentException('Invalid NFC UID format');
        }

        // Conversion exacte en décimal,
        // même au-delà de PHP_INT_MAX.
        $decimal = '0';

        foreach (str_split(strtolower($hex)) as $digit) {
            $carry = hexdec($digit);
            $next = '';

            for ($i = strlen($decimal) - 1; $i >= 0; --$i) {
                $value = (int) $decimal[$i] * 16 + $carry;
                $next = (string) ($value % 10) . $next;
                $carry = intdiv($value, 10);
            }

            $decimal = ($carry > 0 ? (string) $carry : '') . $next;
        }

        return ltrim($decimal, '0') ?: '0';
    }
}
