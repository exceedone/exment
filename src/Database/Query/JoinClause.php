<?php

namespace Exceedone\Exment\Database\Query;

use Illuminate\Database\Query\JoinClause as JoinClauseBase;
use Exceedone\Exment\Database\ExtendedBuilderTrait;

class JoinClause extends JoinClauseBase
{
    use ExtendedBuilderTrait;
    use ComparesTypedColumns;
}
