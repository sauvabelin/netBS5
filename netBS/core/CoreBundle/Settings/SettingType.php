<?php

namespace NetBS\CoreBundle\Settings;

enum SettingType: string
{
    case Text   = 'text';
    case Int    = 'int';
    case Secret = 'secret';
    case Choice = 'choice';
    /** Several values of a choice list, stored comma-separated. */
    case MultiChoice = 'multi_choice';
    case Rule   = 'rule';
}
