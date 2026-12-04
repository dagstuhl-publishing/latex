<?php

namespace Dagstuhl\Latex\Bibliography2;

class DpCell
{
    public const OP_NOOP = 'noop';
    public const OP_INSERT = 'insert';
    public const OP_DELETE = 'delete';
    public const OP_REPLACE = 'replace';
    public const OP_MATCH = 'match';

    public function __construct(
        public int $cost = 0,
        public int $pdfTokenLength = 1,
        public int $srcTokenLength = 1,
        public string $operation = self::OP_NOOP,
        public int $unaccounted = 0
    ) {}
}

