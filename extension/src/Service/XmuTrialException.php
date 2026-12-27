<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

/** 定位到本次草稿中的实际来源，序号和参数行号从 1 开始。 */
final class XmuTrialException extends DomainException
{
    /** @param array{source:string,index?:int,field?:string} $target */
    public function __construct(string $message, public readonly array $target, public readonly array $diagnostics = [])
    {
        parent::__construct($message);
    }
}
