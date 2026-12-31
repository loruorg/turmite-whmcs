<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * What an IPN does.
 */
enum Action
{
    /** A repeat. Nothing changes and the log gets no line. */
    case Drop;
    /** Write the log, and change nothing else. */
    case Record;
    case Credit;
    case Refund;
    /** The payment does not agree with the invoice. */
    case Reject;
}
