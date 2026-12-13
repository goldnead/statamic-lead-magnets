<?php

namespace Goldnead\LeadMagnets\Events;

/**
 * A resource that delivers a file or a link names a mail series, and this
 * address has not been through it: the series may start.
 *
 * Fired once, right after the delivery mail went out, and only when the series
 * is switched on and has never run for the address (see
 * `AutomationsBridge::takesOver()`). It is the start signal for an automation
 * whose trigger is `lead-magnets.series.requested`; the delivery mail itself is
 * unchanged. An access resource does not use this: there the series starts from
 * the access that is granted, and may replace the delivery mail.
 */
class SeriesRequested extends GrantEvent {}
