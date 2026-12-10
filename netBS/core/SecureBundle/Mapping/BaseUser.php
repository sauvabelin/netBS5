<?php

namespace NetBS\SecureBundle\Mapping;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\SoftDeleteable\Traits\SoftDeleteableEntity;
use NetBS\FichierBundle\Mapping\BaseMembre;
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
    LegacyPasswordAuthenticatedUserInterface
{
    use SoftDeleteableEntity;

    /** Fields a non-admin may change on their own account through XEditable. */
    public const SELF_EDITABLE_FIELDS = ['email'];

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
}
