<?php

namespace NetBS\CoreBundle\Settings;

/**
 * One declared setting. Its storage identity is (namespace, key) in netbs_core_parameters, except
 * rule settings, stored in netbs_core_rules with code = id();
 * the section only decides on which card of the Paramètres page it is shown.
 */
final class SettingDefinition
{
    /**
     * @param array<string,string>|\Closure(): array<string,string> $choices value => label, for Choice and
     *        MultiChoice; a closure is only called when the setting is edited or validated
     * @param string|null $context rule context id, for SettingType::Rule
     */
    public function __construct(
        public readonly string $namespace,
        public readonly string $key,
        public readonly SettingType $type,
        public readonly string $label,
        public readonly string $section,
        public readonly ?string $help = null,
        public readonly ?string $default = null,
        public readonly ?int $min = null,
        public readonly ?int $max = null,
        public readonly ?int $minLength = null,
        public readonly array|\Closure $choices = [],
        public readonly ?string $context = null,
    ) {
        // No rule set means the feature's legacy logic applies, so a rule has no default.
        if ($type === SettingType::Rule && ($default !== null || $context === null)) {
            throw new \LogicException(sprintf('Rule setting "%s" needs a context and no default.', $this->id()));
        }
    }

    /** @return array<string,string> value => label */
    public function choiceList(): array
    {
        return $this->choices instanceof \Closure ? ($this->choices)() : $this->choices;
    }

    /** A MultiChoice list of values as its raw value. */
    public static function joinList(array $values): string
    {
        return implode(',', $values);
    }

    /** A MultiChoice raw value as its list of values. @return list<string> */
    public static function splitList(?string $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $raw)), fn(string $v) => $v !== ''));
    }

    public function id(): string
    {
        return $this->namespace . '.' . $this->key;
    }
}
