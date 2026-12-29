<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use RuntimeException;

/** The controller answered, but not with a Redfish service. */
final class NoRedfish extends RuntimeException {}
