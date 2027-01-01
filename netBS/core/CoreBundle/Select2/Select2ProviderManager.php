<?php

namespace NetBS\CoreBundle\Select2;

class Select2ProviderManager
{
    /**
     * @var Select2ProviderInterface[]
     */
    protected $providers = [];

    public function registerProvider(Select2ProviderInterface $provider) {

        $this->providers[]  = $provider;
    }

    public function getProvider($class) {

        foreach($this->providers as $provider)
            if($provider->getManagedClass() == $class)
                return $provider;

        throw new \Exception("No select2 provider found for the class $class.");
    }

    /** Whether everyone may pick this item, even without the right to read it. */
    public function isUnrestricted(object $item): bool {

        foreach($this->providers as $provider)
            if($provider instanceof UnrestrictedSelect2ProviderInterface && is_a($item, $provider->getManagedClass()))
                return true;

        return false;
    }

    public function getProviders() {

        return $this->providers;
    }
}