<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How an address came to be on the members' list.
 */
enum MemberEmailSource: string
{
    /** Copied from the church's contact list. Leaves the list when a later copy no longer has it. */
    case ContactList = 'contact_list';

    /** Approved by an administrator by itself. A copy of the contact list never removes it. */
    case Approved = 'approved';
}
