<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

enum Status: string
{
    case Pass = 'PASS';
    case Fail = 'FAIL';
    case Unknown = 'UNKNOWN';
}
