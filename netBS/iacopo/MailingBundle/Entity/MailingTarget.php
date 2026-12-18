<?php

namespace Iacopo\MailingBundle\Entity;

use App\Entity\BSUser;
use App\Entity\BSGroupe;
use NetBS\CoreBundle\Entity\StoredRule;
use NetBS\FichierBundle\Entity\Fonction;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Iacopo\MailingBundle\Validator\ValidMailingTarget;

#[ORM\Entity(repositoryClass: \Iacopo\MailingBundle\Repository\MailingTargetRepository::class)]
#[ORM\Table(name: 'mailing_target')]
#[ValidMailingTarget]
class MailingTarget
{
    const TYPE_EMAIL = 'email';
    const TYPE_USER = 'user';
    const TYPE_UNITE = 'unite';
    const TYPE_ROLE = 'role';
    const TYPE_LIST = 'list';
    const TYPE_RULE = 'rule';
    const TYPES = [self::TYPE_EMAIL, self::TYPE_USER, self::TYPE_UNITE, self::TYPE_ROLE, self::TYPE_LIST, self::TYPE_RULE];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\ManyToOne(targetEntity: MailingList::class, inversedBy: 'targets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'La liste de diffusion est requise.')]
    private $mailingList;

    #[ORM\Column(type: 'string', length: 50)]
    #[Assert\NotBlank(message: 'Le type est requis.')]
    #[Assert\Choice(choices: self::TYPES, message: 'Type invalide.')]
    private $type;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Assert\Email(message: "L'adresse email n'est pas valide.")]
    #[Assert\Length(max: 255, maxMessage: "L'adresse email ne peut pas dépasser {{ limit }} caractères.")]
    private $targetEmail;

    #[ORM\ManyToOne(targetEntity: BSUser::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private $targetUser;

    #[ORM\ManyToOne(targetEntity: BSGroupe::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private $targetGroup;

    #[ORM\ManyToOne(targetEntity: Fonction::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private $targetFonction;

    #[ORM\ManyToOne(targetEntity: MailingList::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private $targetList;

    /** Membres matching this rule (context "membre") receive the list's mail. */
    #[ORM\OneToOne(targetEntity: StoredRule::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(name: 'target_rule_id', nullable: true)]
    private ?StoredRule $targetRule = null;

    #[ORM\Column(type: 'datetime')]
    private $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMailingList(): ?MailingList
    {
        return $this->mailingList;
    }

    public function setMailingList(?MailingList $mailingList): self
    {
        $this->mailingList = $mailingList;
        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Invalid target type");
        }
        $this->type = $type;
        return $this;
    }

    public function getTargetEmail(): ?string
    {
        return $this->targetEmail;
    }

    public function setTargetEmail(?string $targetEmail): self
    {
        $this->targetEmail = $targetEmail;
        return $this;
    }

    public function getTargetUser(): ?BSUser
    {
        return $this->targetUser;
    }

    public function setTargetUser(?BSUser $targetUser): self
    {
        $this->targetUser = $targetUser;
        return $this;
    }

    public function getTargetGroup(): ?BSGroupe
    {
        return $this->targetGroup;
    }

    public function setTargetGroup(?BSGroupe $targetGroup): self
    {
        $this->targetGroup = $targetGroup;
        return $this;
    }

    public function getTargetFonction(): ?Fonction
    {
        return $this->targetFonction;
    }

    public function setTargetFonction(?Fonction $targetFonction): self
    {
        $this->targetFonction = $targetFonction;
        return $this;
    }

    public function getTargetList(): ?MailingList
    {
        return $this->targetList;
    }

    public function setTargetList(?MailingList $targetList): self
    {
        $this->targetList = $targetList;
        return $this;
    }

    public function getTargetRule(): ?StoredRule
    {
        return $this->targetRule;
    }

    public function getTargetRuleJson(): ?string
    {
        return $this->targetRule?->getDefinition();
    }

    public function setTargetRuleJson(?string $json): void
    {
        $this->targetRule = StoredRule::assign($this->targetRule, 'membre', $json);
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    /**
     * Get the display value for this target
     */
    public function getDisplayValue(): string
    {
        switch ($this->type) {
            case self::TYPE_EMAIL:
                return $this->targetEmail ?? '';
            case self::TYPE_USER:
                return $this->targetUser ? $this->targetUser->getLoginUsername() : '';
            case self::TYPE_UNITE:
                return $this->targetGroup ? $this->targetGroup->getNom() : '';
            case self::TYPE_ROLE:
                return $this->targetFonction ? $this->targetFonction->getNom() : '';
            case self::TYPE_LIST:
                return $this->targetList ? $this->targetList->getName() : '';
            case self::TYPE_RULE:
                return 'Règle';
            default:
                return '';
        }
    }

    public function __toString(): string
    {
        return $this->getDisplayValue();
    }
}
