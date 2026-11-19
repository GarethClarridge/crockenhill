<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A speech part whose treatment cannot be chosen safely, such as mains hum that
 * survives its notch, is held for review rather than published.
 */
class SpeechTreatmentHeld extends ProcessingException {}
