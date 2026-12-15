<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[UniqueEntity(fields: ['email'], message: 'There is already an account with this email')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const ROLE_OWNER  = 'ROLE_OWNER';
    public const ROLE_ADMIN  = 'ROLE_ADMIN';
    public const ROLE_TEAM   = 'ROLE_TEAM';
    public const ROLE_MEMBER = 'ROLE_MEMBER';

    /** The shared anonymous "walk-in" customer that quick POS sales (admin top bar's cart button) are put under. */
    public const ANON_CUSTOMER_ID = 1400;

    public const COMMUNICATION_LANGUAGES = [
        'en' => 'English',
        'cy' => 'Cymraeg (Welsh)',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true, nullable: true)]
    private ?string $email = null;

    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column]
    private ?string $password = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $lastName = null;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $company = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Set on every successful authentication — form login and magic-link login both fire the same LoginSuccessEvent, so one subscriber covers both. Null until their first ever login. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    /** When we last interacted with this contact (note, payment, booking, sale, membership, certification) — kept up to date by LastActivityListener. Null = no recorded interaction; see Tag::isStale(). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastActivityAt = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $optIn = true;

    /** Language the member wants emails and other communications in — one of the COMMUNICATION_LANGUAGES keys. */
    #[ORM\Column(length: 2, options: ['default' => 'en'])]
    private string $communicationLanguage = 'en';

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $phone = null;

    /** S3 object key (not a full URL) for the member's uploaded profile photo — see AvatarUploader. Null until they upload one. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $avatarPath = null;

    /** Admin-only field (a contact/organisation detail, not something a member sets on their own account) — shown on the admin contact view when present. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    /** A supplier we buy from on purchase orders — shown in the PO supplier picker. Admin-only. See purchase-orders-spec.md. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isSupplier = false;

    /** Our account number with this supplier. Only shown while isSupplier is ticked. */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $supplierAccountReference = null;

    /** 6-digit door-disarm PIN for a keyholder (someone who can already open a self-access door with a physical key) — see door-access-spec.md § Keyholder disarm PIN. Never triggers the relay; only suppresses the unexpected-open alarm briefly. Null for everyone else. */
    #[ORM\Column(length: 6, nullable: true, unique: true)]
    private ?string $keyholderPin = null;

    /** This member's access cards — identity, status, and full deploy/lock/replace history. See card-setup.md; at most one row is ever `active` at a time (CardService owns that invariant). */
    #[ORM\OneToMany(targetEntity: AccessCard::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['deployedAt' => 'DESC'])]
    private Collection $accessCards;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $addressLine1 = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $addressLine2 = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $town = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $postcode = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $memo = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateOfBirth = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $emergencyContactName = null;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $emergencyContactPhone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email2 = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email3 = null;

    #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'users')]
    #[ORM\JoinTable(name: 'user_tag')]
    private Collection $tags;

    /** This member's induction/certification records (started/completed), used to gate booking onto restricted events. */
    #[ORM\OneToMany(targetEntity: UserCertification::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['startedAt' => 'DESC'])]
    private Collection $certifications;

    /** This member's payments — donations and (in future) booking payments. */
    #[ORM\OneToMany(targetEntity: Payment::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $payments;

    /** Admin-uploaded documents on this member's profile — qualifications, quotes, etc. Never certification PDFs; those live on UserCertification instead. */
    #[ORM\OneToMany(targetEntity: UserFile::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['uploadedAt' => 'DESC'])]
    private Collection $files;

    /** This member's memberships — a full history, since changing membership is a cancel-and-create process rather than an edit. */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $memberships;

    /** This member's sales orders, as payer/context. */
    #[ORM\OneToMany(targetEntity: SalesOrder::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $salesOrders;

    /** This member's drop-in credit ledger — purchases and redemptions. */
    #[ORM\OneToMany(targetEntity: CreditLedgerEntry::class, mappedBy: 'user', cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $creditLedgerEntries;

    /** The member this one is a dependent of, if any. Used to let dependents inherit the parent's family membership. */
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'dependents')]
    #[ORM\JoinColumn(name: 'parent_id', onDelete: 'SET NULL')]
    private ?User $parent = null;

    /** Members recorded as dependents of this one. */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    #[ORM\OrderBy(['firstName' => 'ASC', 'lastName' => 'ASC'])]
    private Collection $dependents;

    /** When this member was archived (soft-deleted) — their personal details have been scrubbed but their transactional history is kept. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $deletedBy = null;

    /** The team member currently handling this contact, if any — set from the "Assign" control on the contact view. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'assigned_to_id', onDelete: 'SET NULL')]
    private ?User $assignedTo = null;

    /**
     * Team members following this contact — each is emailed about new team notes, replies from
     * the contact, and emails sent to them by someone else (see ContactWatchMailer). Unlike
     * assignedTo there can be any number. Toggled from "Watch" on the contact view, and switched
     * on automatically for whoever sends this contact a one-to-one email.
     */
    #[ORM\ManyToMany(targetEntity: self::class)]
    #[ORM\JoinTable(name: 'user_watcher')]
    #[ORM\JoinColumn(name: 'user_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'watcher_id', onDelete: 'CASCADE')]
    private Collection $watchers;

    /** Who added this contact, if it was an admin action (see UserService::createContact()) — null for self-registration and other member-initiated signups. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'created_by_id', onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    public function __construct()
    {
        $this->createdAt      = new \DateTimeImmutable();
        $this->roles          = [self::ROLE_MEMBER];
        $this->tags           = new ArrayCollection();
        $this->certifications = new ArrayCollection();
        $this->payments       = new ArrayCollection();
        $this->files          = new ArrayCollection();
        $this->memberships    = new ArrayCollection();
        $this->salesOrders    = new ArrayCollection();
        $this->creditLedgerEntries = new ArrayCollection();
        $this->dependents     = new ArrayCollection();
        $this->accessCards    = new ArrayCollection();
        $this->watchers       = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    public function getRoles(): array
    {
        $roles   = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    public function isOwner(): bool
    {
        return in_array(self::ROLE_OWNER, $this->roles, true);
    }

    /** Admin or owner — owners inherit every admin permission (see role_hierarchy in security.yaml). */
    public function isAdmin(): bool
    {
        return $this->isOwner() || in_array(self::ROLE_ADMIN, $this->roles, true);
    }

    /** Any team role — team, admin or owner. */
    public function isStaff(): bool
    {
        return $this->isAdmin() || in_array(self::ROLE_TEAM, $this->roles, true);
    }

    /** The single stored role this user holds (owner > admin > team > member). */
    public function getPrimaryRole(): string
    {
        return match (true) {
            $this->isOwner()                                 => self::ROLE_OWNER,
            in_array(self::ROLE_ADMIN, $this->roles, true)   => self::ROLE_ADMIN,
            in_array(self::ROLE_TEAM, $this->roles, true)    => self::ROLE_TEAM,
            default                                          => self::ROLE_MEMBER,
        };
    }

    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function setFirstName(?string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function setLastName(?string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    /** "First Last", falling back to the email, or a generic label if there's neither (an archived member has both scrubbed). */
    public function getDisplayName(): string
    {
        return trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''))
            ?: ($this->email ?: 'Member #' . $this->id);
    }

    /**
     * The name to head this contact with wherever their company matters too: "First Last (Company)"
     * when they have both, just the company for a company-only contact, otherwise getDisplayName().
     */
    /**
     * First name plus the first letter of the surname, e.g. "James.B" — compact enough for task
     * cards. Falls back to whichever part exists, then the display name.
     */
    public function getShortName(): string
    {
        $first = trim($this->firstName ?? '');
        $last  = trim($this->lastName ?? '');
        if ($first !== '' && $last !== '') {
            return $first . '.' . mb_strtoupper(mb_substr($last, 0, 1));
        }
        return $first !== '' ? $first : ($last !== '' ? $last : $this->getDisplayName());
    }

    public function getDisplayNameWithCompany(): string
    {
        if (!$this->company) {
            return $this->getDisplayName();
        }

        $hasName = trim(($this->firstName ?? '') . ($this->lastName ?? '')) !== '';

        return $hasName ? $this->getDisplayName() . ' (' . $this->company . ')' : $this->company;
    }

    public function getCompany(): ?string
    {
        return $this->company;
    }

    public function setCompany(?string $company): static
    {
        $this->company = $company;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(\DateTimeImmutable $lastLoginAt): static
    {
        $this->lastLoginAt = $lastLoginAt;
        return $this;
    }

    public function getLastActivityAt(): ?\DateTimeImmutable
    {
        return $this->lastActivityAt;
    }

    public function setLastActivityAt(?\DateTimeImmutable $lastActivityAt): static
    {
        $this->lastActivityAt = $lastActivityAt;
        return $this;
    }

    public function isOptIn(): bool
    {
        return $this->optIn;
    }

    public function setOptIn(bool $optIn): static
    {
        $this->optIn = $optIn;
        return $this;
    }

    public function getCommunicationLanguage(): string
    {
        return $this->communicationLanguage;
    }

    public function setCommunicationLanguage(string $communicationLanguage): static
    {
        $this->communicationLanguage = $communicationLanguage;
        return $this;
    }

    public function eraseCredentials(): void {}

    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function hasTag(Tag $tag): bool
    {
        return $this->tags->contains($tag);
    }

    public function addTag(Tag $tag): static
    {
        if (!$this->tags->contains($tag)) {
            $this->tags->add($tag);
        }
        return $this;
    }

    public function removeTag(Tag $tag): static
    {
        $this->tags->removeElement($tag);
        return $this;
    }

    /** This member's induction/certification records, most recently started first. */
    public function getCertifications(): Collection
    {
        return $this->certifications;
    }

    /** Whether this member holds an approved (and not cancelled) induction for the given certification. */
    public function hasCertification(Certification $certification): bool
    {
        foreach ($this->certifications as $record) {
            if ($record->getCertification() === $certification && $record->isHeld()) {
                return true;
            }
        }
        return false;
    }

    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $phone): static { $this->phone = $phone; return $this; }

    public function getAvatarPath(): ?string { return $this->avatarPath; }
    public function setAvatarPath(?string $avatarPath): static { $this->avatarPath = $avatarPath; return $this; }

    public function getWebsite(): ?string { return $this->website; }
    public function setWebsite(?string $website): static { $this->website = $website; return $this; }

    public function isSupplier(): bool { return $this->isSupplier; }
    public function setIsSupplier(bool $isSupplier): static { $this->isSupplier = $isSupplier; return $this; }

    public function getSupplierAccountReference(): ?string { return $this->supplierAccountReference; }
    public function setSupplierAccountReference(?string $supplierAccountReference): static { $this->supplierAccountReference = $supplierAccountReference; return $this; }

    /** How a supplier is named on purchase orders: the company, falling back to the person's name. */
    public function getSupplierName(): string { return $this->company ?: $this->getDisplayName(); }

    public function getKeyholderPin(): ?string { return $this->keyholderPin; }
    public function setKeyholderPin(?string $keyholderPin): static { $this->keyholderPin = $keyholderPin; return $this; }
    public function isKeyholder(): bool { return $this->keyholderPin !== null; }

    public function getAccessCards(): Collection { return $this->accessCards; }

    /** This member's current active card, if any — prefer AccessCardRepository::findActiveForUser() for a targeted lookup that doesn't load the whole history collection first. */
    public function getActiveAccessCard(): ?AccessCard
    {
        foreach ($this->accessCards as $card) {
            if ($card->isActive()) {
                return $card;
            }
        }

        return null;
    }

    public function getAddressLine1(): ?string { return $this->addressLine1; }
    public function setAddressLine1(?string $addressLine1): static { $this->addressLine1 = $addressLine1; return $this; }

    public function getAddressLine2(): ?string { return $this->addressLine2; }
    public function setAddressLine2(?string $addressLine2): static { $this->addressLine2 = $addressLine2; return $this; }

    public function getTown(): ?string { return $this->town; }
    public function setTown(?string $town): static { $this->town = $town; return $this; }

    public function getPostcode(): ?string { return $this->postcode; }
    public function setPostcode(?string $postcode): static { $this->postcode = $postcode; return $this; }

    public function getMemo(): ?string { return $this->memo; }
    public function setMemo(?string $memo): static { $this->memo = $memo; return $this; }

    public function getDateOfBirth(): ?\DateTimeImmutable { return $this->dateOfBirth; }
    public function setDateOfBirth(?\DateTimeImmutable $dateOfBirth): static { $this->dateOfBirth = $dateOfBirth; return $this; }

    public function getAge(): ?int
    {
        return $this->dateOfBirth?->diff(new \DateTimeImmutable('today'))->y;
    }

    public function isAdult(): bool
    {
        return $this->getAge() !== null && $this->getAge() >= 18;
    }

    public function getEmergencyContactName(): ?string { return $this->emergencyContactName; }
    public function setEmergencyContactName(?string $emergencyContactName): static { $this->emergencyContactName = $emergencyContactName; return $this; }

    public function getEmergencyContactPhone(): ?string { return $this->emergencyContactPhone; }
    public function setEmergencyContactPhone(?string $emergencyContactPhone): static { $this->emergencyContactPhone = $emergencyContactPhone; return $this; }

    /** This member's own emergency contact name, falling back per-field to the family parent's for a dependent who hasn't set their own. */
    public function getEffectiveEmergencyContactName(): ?string
    {
        return $this->emergencyContactName ?? $this->parent?->getEmergencyContactName();
    }

    /** This member's own emergency contact phone, falling back per-field to the family parent's for a dependent who hasn't set their own. */
    public function getEffectiveEmergencyContactPhone(): ?string
    {
        return $this->emergencyContactPhone ?? $this->parent?->getEmergencyContactPhone();
    }

    /** Whether there's a usable emergency contact on file for this member — their own, or (for a dependent) inherited from their family parent. Gates booking onto a certification-restricted event. */
    public function hasCompleteEmergencyContact(): bool
    {
        return $this->getEffectiveEmergencyContactName() !== null && $this->getEffectiveEmergencyContactPhone() !== null;
    }

    public function getEmail2(): ?string { return $this->email2; }
    public function setEmail2(?string $email2): static { $this->email2 = $email2; return $this; }

    public function getEmail3(): ?string { return $this->email3; }
    public function setEmail3(?string $email3): static { $this->email3 = $email3; return $this; }

    /** Stores an email in the next available alternate slot. Returns false if all slots are full. */
    public function addAlternateEmail(string $email): bool
    {
        if (!$this->email2) { $this->email2 = $email; return true; }
        if (!$this->email3) { $this->email3 = $email; return true; }
        return false;
    }

    /** This member's payments, most recent first. */
    public function getPayments(): Collection { return $this->payments; }

    /** This member's admin-uploaded documents, most recently uploaded first. Never includes certification PDFs. */
    public function getFiles(): Collection { return $this->files; }

    /** This member's memberships, most recent first. */
    public function getMemberships(): Collection { return $this->memberships; }

    /** This member's sales orders (as payer/context), most recent first. */
    public function getSalesOrders(): Collection { return $this->salesOrders; }

    /** This member's credit ledger entries, most recent first. */
    public function getCreditLedgerEntries(): Collection { return $this->creditLedgerEntries; }

    /** Current drop-in credit balance — the sum of every recorded ledger entry. */
    public function getCreditBalance(): int
    {
        $total = 0;
        foreach ($this->creditLedgerEntries as $entry) {
            $total += $entry->getCreditChange();
        }
        return $total;
    }

    /** The member's current membership — pending or active — if any. */
    public function getCurrentMembership(): ?Membership
    {
        foreach ($this->memberships as $membership) {
            if (in_array($membership->getStatus(), [Membership::STATUS_PENDING, Membership::STATUS_ACTIVE], true)) {
                return $membership;
            }
        }
        return null;
    }

    /**
     * The membership whose restrictions and benefits apply to this member: their own current
     * membership if they hold one, otherwise — for a dependent — the family parent's. Dependents
     * don't hold Memberships of their own; they inherit the primary member's.
     */
    public function getEffectiveMembership(): ?Membership
    {
        return $this->getCurrentMembership() ?? $this->parent?->getCurrentMembership();
    }

    /** The address that should receive this member's certification emails — their own, or the family parent's for a dependent, who has no login of their own to receive/act on them directly. */
    public function getCertificationNotificationEmail(): ?string
    {
        return $this->parent?->getEmail() ?? $this->email;
    }

    /** Whether this member's (or, for a dependent, their family's) currently active membership matches the given type — gates a membership-priced event ticket. */
    public function hasActiveMembershipType(MembershipType $membershipType): bool
    {
        $membership = $this->getEffectiveMembership();
        return $membership !== null && $membership->isCurrentlyActive() && $membership->getMembershipType() === $membershipType;
    }

    /** Whether this member can cover a free booking on {event} via whichever of membership/credit it actually accepts — their own (or inherited) active membership, or a spare drop-in credit on their own account. */
    public function canCoverMembershipOrCreditBooking(Event $event): bool
    {
        if ($event->acceptsMembership()) {
            $membership = $this->getEffectiveMembership();
            if ($membership !== null && $membership->isCurrentlyActive()) {
                return true;
            }
        }

        return $event->acceptsCredit() && $this->getCreditBalance() > 0;
    }

    /** The member this one is a dependent of, if any. */
    public function getParent(): ?User { return $this->parent; }
    public function setParent(?User $parent): static { $this->parent = $parent; return $this; }

    /** Members recorded as dependents of this one. */
    public function getDependents(): Collection { return $this->dependents; }

    public function hasDependents(): bool { return !$this->dependents->isEmpty(); }

    /** The parent of this member's family group — this member itself if it has dependents, otherwise its parent. Null if not part of a family group. */
    public function getFamilyParent(): ?User
    {
        return $this->parent ?? ($this->hasDependents() ? $this : null);
    }

    /** Everyone in this member's family group (the parent plus all its dependents), or empty if it's not part of one. */
    public function getFamily(): array
    {
        $parent = $this->getFamilyParent();

        return $parent ? [$parent, ...$parent->getDependents()] : [];
    }

    public function getDeletedAt(): ?\DateTimeImmutable { return $this->deletedAt; }
    public function setDeletedAt(?\DateTimeImmutable $deletedAt): static { $this->deletedAt = $deletedAt; return $this; }

    public function getDeletedBy(): ?User { return $this->deletedBy; }
    public function setDeletedBy(?User $deletedBy): static { $this->deletedBy = $deletedBy; return $this; }

    public function getAssignedTo(): ?User { return $this->assignedTo; }
    public function setAssignedTo(?User $assignedTo): static { $this->assignedTo = $assignedTo; return $this; }

    /** @return Collection<int, User> */
    public function getWatchers(): Collection { return $this->watchers; }
    public function isWatchedBy(User $user): bool { return $this->watchers->contains($user); }

    public function addWatcher(User $user): static
    {
        if (!$this->watchers->contains($user)) {
            $this->watchers->add($user);
        }
        return $this;
    }

    public function removeWatcher(User $user): static
    {
        $this->watchers->removeElement($user);
        return $this;
    }

    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(?User $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function isDeleted(): bool { return $this->deletedAt !== null; }
}
