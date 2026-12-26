<?php

namespace App\Services\SchedulesDirect;

/** Credentials were refused. Never retry: Schedules Direct locks accounts after repeated failures. */
class SdAuthException extends SdException {}
