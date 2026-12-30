<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Query\InsertQuery;
use Cake\ORM\Table;

class AuditLogsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('audit_logs');
        $this->belongsTo('Users');
    }

    public function insertQuery(): InsertQuery
    {
        return parent::insertQuery()->epilog('RETURNING id');
    }
}
