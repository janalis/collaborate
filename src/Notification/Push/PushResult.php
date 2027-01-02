<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Notification\Push;

/** What a push service answered. */
enum PushResult
{
    case Sent;

    /** The browser unsubscribed (404, 410): its subscription is removed. */
    case Expired;

    /** Not now: the push service did not answer, failed (5xx) or asks to slow down (429). Through a bus, retried. */
    case Failed;

    /** Never: the push service refuses the push as it is (400, 403, 413), or its keys are unusable. Not retried. */
    case Refused;
}
