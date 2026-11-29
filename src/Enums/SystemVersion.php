<?php

namespace Exceedone\Exment\Enums;

class SystemVersion extends EnumBase
{
    public const ERROR = -1;
    public const LATEST = 1;
    public const HAS_NEXT = 2;
    public const DEV = 3;
    /** a pre-release (alpha, beta, RC) newer than the latest stable version */
    public const PRE_RELEASE = 4;
}
