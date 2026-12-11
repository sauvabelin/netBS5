<?php

namespace NetBS\SecureBundle\Mapping;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\SoftDeleteable\Traits\SoftDeleteableEntity;
use NetBS\FichierBundle\Mapping\BaseMembre;
use Scheb\TwoFactorBundle\Model\Email\TwoFactorInterface as EmailTwoFactorInterface;
use Scheb\TwoFactorBundle\Model\PreferredProviderInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface as TotpTwoFactorInterface;
use Scheb\TwoFactorBundle\Model\TrustedDeviceInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;

#[ORM\MappedSuperclass]
#[UniqueEntity(fields: ['membre'])]
#[UniqueEntity(fields: ['username'], message: "Ce nom d'utilisateur est déjà pris.")]
#[UniqueEntity(fields: ['email'], message: "Cette adresse email est déjà utilisée.")]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt', timeAware: false, hardDelete: false)]
class BaseUser implements
    EquatableInterface,
    UserInterface,
    LegacyPasswordAuthenticatedUserInterface,
    TotpTwoFactorInterface,
    EmailTwoFactorInterface,
    TrustedDeviceInterface,
    PreferredProviderInterface
{
    use SoftDeleteableEntity;

    /** Account fields a non-admin may change inline (x-editable). The email has its own verified flow. */
    public const SELF_EDITABLE_FIELDS = [];

    /** How long an emailed login code stays valid. */
    public const EMAIL_AUTH_CODE_TTL = 600;

    /**
     * @var int
     */
    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected $id;

    /**
     * @var string
     */
    #[ORM\Column(name: 'username', type: 'string', length: 255, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    protected $username;

    /**
     * @var string
     */
    #[ORM\Column(name: 'password', type: 'string', length: 255)]
    protected $password;

    /**
     * @var string
     */
    #[ORM\Column(name: 'email', type: 'string', length: 255, nullable: true, unique: true)]
    #[Assert\Email]
    protected $email;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'isActive', type: 'boolean')]
    protected $isActive;

    /**
     * @var BaseMembre
     */
    protected $membre;

    /**
     * @var \DateTime
     */
    #[ORM\Column(name: 'dateAdded', type: 'datetime')]
    protected $dateAdded;

    /**
     * @var string
     */
    #[ORM\Column(name: 'salt', type: 'string', length: 255, nullable: true)]
    protected $salt;

    /**
     * Watermark for session invalidation: any session whose login predates this
     * value is logged out by SessionInvalidationListener.
     */
    #[ORM\Column(name: 'password_changed_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $passwordChangedAt = null;

    /** TOTP shared secret, encrypted at rest; the method is active only once confirmed ($totpEnabledAt). */
    #[ORM\Column(name: 'totp_secret', type: 'encrypted_string', length: 255, nullable: true)]
    protected ?string $totpSecret = null;

    #[ORM\Column(name: 'totp_enabled_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $totpEnabledAt = null;

    #[ORM\Column(name: 'email_auth_enabled', type: 'boolean', options: ['default' => 0])]
    protected bool $emailAuthEnabled = false;

    /** Pending emailed login code (scheb's storage). */
    #[ORM\Column(name: 'email_auth_code', type: 'string', length: 255, nullable: true)]
    protected ?string $emailAuthCode = null;

    #[ORM\Column(name: 'email_auth_code_sent_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $emailAuthCodeSentAt = null;

    /** @var string[]|null hashes of the unused backup codes */
    #[ORM\Column(name: 'backup_codes', type: 'json', nullable: true)]
    protected ?array $backupCodes = null;

    /** Bumped to revoke every trusted-browser cookie. */
    #[ORM\Column(name: 'trusted_version', type: 'integer', options: ['default' => 0])]
    protected int $trustedVersion = 0;

    #[ORM\Column(name: 'email_verified_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $emailVerifiedAt = null;

    /** New address awaiting confirmation through the verification link. */
    #[ORM\Column(name: 'pending_email', type: 'string', length: 255, nullable: true)]
    protected ?string $pendingEmail = null;

    /**
     * @var BaseRole[]
     */
    protected $roles;

    /**
     * @var BaseAutorisation[]
     */
    protected $autorisations;

    public function __construct()
    {
        $this->isActive         = true;
        $this->dateAdded        = new \DateTime();
        $this->roles            = new ArrayCollection();
        $this->autorisations    = new ArrayCollection();
    }

    public function __toString()
    {
        return $this->membre ? $this->membre->getFullName() : $this->getLoginUsername();
    }

    /**
     * @param UserInterface $user
     * @return bool
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof BaseUser && $user->getId() === $this->getId();
    }

    /**
     * Get id
     *
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * @return int|null
     */
    public function getMembreId() {

        return $this->membre ? $this->membre->getId() : null;
    }

    /**
     * Set username
     *
     * @param string $username
     *
     * @return BaseUser
     */
    public function setUsername($username)
    {
        $this->username = $username;

        return $this;
    }

    /**
     * Get username
     *
     * @return string
     */
    public function getUsername()
    {
        return $this->username;
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    /**
     * The name shown to people and typed at sign-in. The username stays the
     * permanent identifier behind the scenes; subclasses may let this differ.
     */
    public function getLoginUsername(): ?string
    {
        return $this->username;
    }

    /** The login username, falling back to the identifier when a subclass has none. */
    public function getDisplayUsername(): string
    {
        return $this->getLoginUsername() ?? $this->getUserIdentifier();
    }

    /**
     * Set password
     *
     * @param string $password
     *
     * @return BaseUser
     */
    public function setPassword($password)
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Get password
     *
     * @return string
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function getPasswordChangedAt(): ?\DateTimeImmutable
    {
        return $this->passwordChangedAt;
    }

    public function setPasswordChangedAt(?\DateTimeImmutable $when): self
    {
        $this->passwordChangedAt = $when;
        return $this;
    }

    /**
     * Set membre
     *
     * @param BaseMembre $membre
     * @return self
     */
    public function setMembre($membre)
    {
        $this->membre = $membre;
        return $this;
    }

    /**
     * Get membre
     *
     * @return BaseMembre
     */
    public function getMembre()
    {
        return $this->membre;
    }

    /**
     * Get email
     *
     * @return string
     */
    public function getEmail()
    {
        return $this->email;
    }

    /**
     * @param string $email
     * @return self
     */
    public function setEmail($email)
    {
        $this->email = $email;
        return $this;
    }

    /**
     * The account's own address: the only one security mail goes to (never the
     * membre fallback of getSendableEmail()).
     */
    public function getAccountEmail(): ?string
    {
        return $this->getEmail();
    }

    public function getSendableEmail() {

        if($this->email)
            return $this->email;

        if($this->getMembre() && $this->getMembre()->getSendableEmail())
            return $this->getMembre()->getSendableEmail()->getEmail();
    }

    /**
     * Set isActive
     *
     * @param boolean $isActive
     *
     * @return self
     */
    public function setIsActive($isActive)
    {
        $this->isActive = $isActive;

        return $this;
    }

    /**
     * Get isActive
     *
     * @return bool
     */
    public function getIsActive()
    {
        return $this->isActive;
    }

    /**
     * Set dateAdded
     *
     * @param \DateTime $dateAdded
     *
     * @return self
     */
    public function setDateAdded($dateAdded)
    {
        $this->dateAdded = $dateAdded;

        return $this;
    }

    /**
     * Get dateAdded
     *
     * @return \DateTime
     */
    public function getDateAdded()
    {
        return $this->dateAdded;
    }

    /**
     * Get roles
     *
     * @return BaseRole[]
     */
    public function getAllRoles()
    {
        // A temporary password grants nothing until the user chooses their own.
        if ($this->mustChangePassword())
            return [];

        $roles  = [];
        foreach($this->roles as $role)
            $roles = array_merge($roles, $role->getChildrenRecursive());

        if($this->membre)
            foreach($this->getMembre()->getActivesAttributions() as $attribution)
                foreach($attribution->getFonction()->getRoles() as $role)
                    $roles = array_merge($roles, $role->getChildrenRecursive());

        return $roles;
    }

    /**
     * Whether the account still uses a temporary password. Such an account is denied
     * everything except choosing its own password.
     */
    public function mustChangePassword(): bool
    {
        return false;
    }

    public function getRoles(): array
    {
        return $this->roles->toArray();
    }

    public function getRolesAsString() {

        $roles  = [];
        foreach ($this->getAllRoles() as $role)
            $roles[] = $role->getRole();

        return $roles;
    }

    /**
     * @return BaseRole[]
     */
    public function getDirectRoles() {

        return $this->roles->toArray();
    }

    /**
     * @param $rolestr
     * @return bool
     */
    public function hasRole($rolestr) {

        foreach($this->getAllRoles() as $role)
            if($role->getRole() === $rolestr)
                return true;

        return false;
    }

    public function addRole(BaseRole $role) {

        $this->roles[] = $role;
        return $this;
    }

    public function removeRole(BaseRole $role) {

        $this->roles->removeElement($role);
        return $this;
    }

    public function setSalt(?string $salt): static
    {
        $this->salt = $salt;

        return $this;
    }

    /**
     * Get salt
     *
     * @return string
     */
    public function getSalt(): ?string
    {
        return $this->salt;
    }

    public function eraseCredentials(): void
    {
    }

    public function __serialize(): array
    {
        return [
            $this->id,
            $this->username,
            $this->password
        ];
    }

    public function __unserialize(array $data): void
    {
        [
            $this->id,
            $this->username,
            $this->password,
        ] = $data;
    }

    /** @deprecated */
    public function serialize()
    {
        return serialize($this->__serialize());
    }

    /** @deprecated */
    public function unserialize($serialized)
    {
        $this->__unserialize(unserialize($serialized));
    }

    public function isAccountNonExpired()
    {
        return true;
    }

    public function isAccountNonLocked()
    {
        return $this->isActive;
    }

    public function isCredentialsNonExpired()
    {
        return true;
    }

    public function isEnabled()
    {
        return $this->isActive;
    }

    /**
     * @return BaseAutorisation[]
     */
    public function getAutorisations()
    {
        return $this->autorisations;
    }

    public function addAutorisation(BaseAutorisation $autorisation) {
        $this->autorisations->add($autorisation);
    }

    public function removeAutorisation(BaseAutorisation $autorisation) {
        $this->autorisations->removeElement($autorisation);
    }

    // --- Two-factor authentication -------------------------------------------------

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpSecret !== null && $this->totpEnabledAt !== null;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return (string) $this->getLoginUsername();
    }

    /** Available whenever a secret is set, so enrollment can confirm a first code. */
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if ($this->totpSecret === null) {
            return null;
        }

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function setTotpSecret(?string $secret): static
    {
        $this->totpSecret = $secret;

        return $this;
    }

    public function getTotpEnabledAt(): ?\DateTimeImmutable
    {
        return $this->totpEnabledAt;
    }

    public function confirmTotp(\DateTimeImmutable $at): static
    {
        $this->totpEnabledAt = $at;

        return $this;
    }

    public function disableTotp(): static
    {
        $this->totpSecret = null;
        $this->totpEnabledAt = null;

        return $this;
    }

    public function isEmailAuthEnabled(): bool
    {
        return $this->emailAuthEnabled && $this->isEmailVerified();
    }

    public function setEmailAuthEnabled(bool $enabled): static
    {
        $this->emailAuthEnabled = $enabled;

        return $this;
    }

    public function getEmailAuthRecipient(): string
    {
        return (string) $this->getAccountEmail();
    }

    /** Null once the code is older than EMAIL_AUTH_CODE_TTL: an expired code matches nothing. */
    public function getEmailAuthCode(): ?string
    {
        if ($this->emailAuthCode === null || $this->emailAuthCodeSentAt === null) {
            return null;
        }
        if (time() - $this->emailAuthCodeSentAt->getTimestamp() > self::EMAIL_AUTH_CODE_TTL) {
            return null;
        }

        return $this->emailAuthCode;
    }

    public function setEmailAuthCode(string $authCode): void
    {
        $this->emailAuthCode = $authCode;
        $this->emailAuthCodeSentAt = new \DateTimeImmutable();
    }

    public function clearEmailAuthCode(): void
    {
        $this->emailAuthCode = null;
        $this->emailAuthCodeSentAt = null;
    }

    /** The stored switch, whatever the email's verification state (isEmailAuthEnabled() needs both). */
    public function isEmailAuthSwitchedOn(): bool
    {
        return $this->emailAuthEnabled;
    }

    public function getTrustedTokenVersion(): int
    {
        return $this->trustedVersion;
    }

    public function bumpTrustedVersion(): void
    {
        $this->trustedVersion++;
    }

    public function getPreferredTwoFactorProvider(): ?string
    {
        if ($this->isTotpAuthenticationEnabled()) {
            return 'totp';
        }
        if ($this->isEmailAuthEnabled()) {
            return 'email';
        }

        return null;
    }

    /** @return string[] */
    public function getBackupCodeHashes(): array
    {
        return $this->backupCodes ?? [];
    }

    /** @param string[] $hashes */
    public function setBackupCodeHashes(array $hashes): static
    {
        $this->backupCodes = array_values($hashes);

        return $this;
    }

    public function isEmailVerified(): bool
    {
        return $this->getEmail() !== null && $this->getEmail() !== '' && $this->emailVerifiedAt !== null;
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function markEmailVerified(\DateTimeImmutable $at): static
    {
        $this->emailVerifiedAt = $at;

        return $this;
    }

    public function markEmailUnverified(): static
    {
        $this->emailVerifiedAt = null;

        return $this;
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    public function setPendingEmail(?string $email): static
    {
        $this->pendingEmail = $email;

        return $this;
    }
}
