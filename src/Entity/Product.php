<?php

namespace App\Entity;

use App\Repository\ProductRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A sellable item. Holds the fields common to every product type; SalesOrderRow (to follow) will
 * reference products through this single productId regardless of type. Type-specific fields live
 * in a thin 1:1 extension table keyed on productId — see StockProduct, CreditProduct,
 * MembershipProduct, EventTicketProduct. Service products need no extension table.
 */
#[ORM\Entity(repositoryClass: ProductRepository::class)]
class Product
{
    public const TYPE_STOCK        = 'stock';
    public const TYPE_SERVICE      = 'service';
    public const TYPE_CREDIT       = 'credit';
    public const TYPE_MEMBERSHIP   = 'membership';
    public const TYPE_EVENT_TICKET = 'event_ticket';

    public const VAT_STANDARD = 'standard';
    public const VAT_REDUCED  = 'reduced';
    public const VAT_ZERO     = 'zero';
    public const VAT_EXEMPT   = 'exempt';

    /** UK VAT rate per code, as a fraction. Used for purchase order totals; sales don't break VAT out. */
    public const VAT_RATES = [
        self::VAT_STANDARD => 0.20,
        self::VAT_REDUCED  => 0.05,
        self::VAT_ZERO     => 0.0,
        self::VAT_EXEMPT   => 0.0,
    ];

    public const VAT_LABELS = [
        self::VAT_STANDARD => 'Standard rate',
        self::VAT_REDUCED  => 'Reduced rate',
        self::VAT_ZERO     => 'Zero rated',
        self::VAT_EXEMPT   => 'Exempt',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $name;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $shortDescription = null;

    /** Longer plain-text description, shown on the item's own shop page (line breaks kept). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /**
     * Products sharing the same name form a flat variant group (e.g. several "Climbing shoes"
     * products). variantName/variantValue distinguish the variants within that group (e.g.
     * "Size" / "Small") — both are per-product; only the group name is kept in sync across them.
     */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $variantName = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $variantValue = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 8, scale: 2)]
    private string $price;

    #[ORM\Column(length: 20)]
    private string $vatCode = self::VAT_STANDARD;

    #[ORM\Column(length: 20)]
    private string $productType;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    /** S3 object key (not a full URL) for this product's photo — see ProductImageUploader. Null until an admin assigns one. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imageS3Key = null;

    #[ORM\OneToOne(mappedBy: 'product', targetEntity: StockProduct::class, cascade: ['persist', 'remove'])]
    private ?StockProduct $stockProduct = null;

    #[ORM\OneToOne(mappedBy: 'product', targetEntity: CreditProduct::class, cascade: ['persist', 'remove'])]
    private ?CreditProduct $creditProduct = null;

    #[ORM\OneToOne(mappedBy: 'product', targetEntity: MembershipProduct::class, cascade: ['persist', 'remove'])]
    private ?MembershipProduct $membershipProduct = null;

    #[ORM\OneToOne(mappedBy: 'product', targetEntity: EventTicketProduct::class, cascade: ['persist', 'remove'])]
    private ?EventTicketProduct $eventTicketProduct = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getShortDescription(): ?string
    {
        return $this->shortDescription;
    }

    public function setShortDescription(?string $shortDescription): static
    {
        $this->shortDescription = $shortDescription;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getVariantName(): ?string
    {
        return $this->variantName;
    }

    public function setVariantName(?string $variantName): static
    {
        $this->variantName = $variantName;
        return $this;
    }

    public function getVariantValue(): ?string
    {
        return $this->variantValue;
    }

    public function setVariantValue(?string $variantValue): static
    {
        $this->variantValue = $variantValue;
        return $this;
    }

    public function getPrice(): string
    {
        return $this->price;
    }

    public function setPrice(string $price): static
    {
        $this->price = $price;
        return $this;
    }

    public function getVatCode(): string
    {
        return $this->vatCode;
    }

    public function setVatCode(string $vatCode): static
    {
        $this->vatCode = $vatCode;
        return $this;
    }

    public function getVatCodeLabel(): string
    {
        return match ($this->vatCode) {
            self::VAT_STANDARD => 'Standard rate',
            self::VAT_REDUCED => 'Reduced rate',
            self::VAT_ZERO => 'Zero rated',
            self::VAT_EXEMPT => 'Exempt',
            default => $this->vatCode,
        };
    }

    public function getProductType(): string
    {
        return $this->productType;
    }

    public function setProductType(string $productType): static
    {
        $this->productType = $productType;
        return $this;
    }

    public function getProductTypeLabel(): string
    {
        return match ($this->productType) {
            self::TYPE_STOCK => 'Stock',
            self::TYPE_SERVICE => 'Service',
            self::TYPE_CREDIT => 'Credit',
            self::TYPE_MEMBERSHIP => 'Membership',
            self::TYPE_EVENT_TICKET => 'Event ticket',
            default => $this->productType,
        };
    }

    /** Whether a sale of this product is "for" a specific person rather than just the payer — a SalesOrderRow of this type may only appear once per beneficiary in an order, at qty 1. */
    public function requiresBeneficiary(): bool
    {
        return in_array($this->productType, [self::TYPE_MEMBERSHIP, self::TYPE_CREDIT, self::TYPE_EVENT_TICKET], true);
    }

    /**
     * Whether one sale line can hold more than one of this: a stock or service item, or a ticket for
     * an event with no certification restrictions (no per-person check, so several anonymous seats
     * can go on one line, e.g. 3 places on an open film night). Memberships, credits and restricted
     * tickets are one per person.
     */
    public function allowsMultipleQty(): bool
    {
        if (!$this->requiresBeneficiary()) {
            return true;
        }

        return $this->productType === self::TYPE_EVENT_TICKET
            && $this->eventTicketProduct !== null
            && $this->eventTicketProduct->getEvent()->getRestrictions()->isEmpty();
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function getStockProduct(): ?StockProduct
    {
        return $this->stockProduct;
    }

    public function getCreditProduct(): ?CreditProduct
    {
        return $this->creditProduct;
    }

    public function getMembershipProduct(): ?MembershipProduct
    {
        return $this->membershipProduct;
    }

    public function getEventTicketProduct(): ?EventTicketProduct
    {
        return $this->eventTicketProduct;
    }

    public function getImageS3Key(): ?string
    {
        return $this->imageS3Key;
    }

    public function setImageS3Key(?string $imageS3Key): static
    {
        $this->imageS3Key = $imageS3Key;
        return $this;
    }
}
