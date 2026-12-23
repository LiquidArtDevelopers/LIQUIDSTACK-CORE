<?php
declare(strict_types=1);
namespace App\Core\Modules\Migrations;

use App\Core\Database\MySqlServerCapabilities;
use App\Core\Database\SqlCheckExpressionCanonicalizer;
use InvalidArgumentException;
use PDO;

/**
 * Deliberately narrow declarative DDL: existing VARCHAR columns become nullable
 * and existing CHECK expressions are replaced. No callbacks, arbitrary SQL,
 * table/column renames, new columns, type narrowing or generated identifiers.
 */
final class MySqlSchemaWidening
{
    public static function normalize(array $operations): array
    {
        if (!array_is_list($operations) || $operations === []) self::invalid();
        $tables=[];
        foreach ($operations as &$operation) {
            if (!is_array($operation) || array_diff(array_keys($operation), ['table','nullable_columns','replace_checks']) !== []
                || !self::identifier($operation['table']??null) || isset($tables[$operation['table']])) self::invalid();
            $tables[$operation['table']]=true;
            $columns=$operation['nullable_columns']??[];
            if (!is_array($columns) || ($columns!==[] && array_is_list($columns))) self::invalid();
            foreach ($columns as $column=>$type) if (!self::identifier($column) || !is_string($type)
                || preg_match('/\AVARCHAR\(([1-9][0-9]{0,4})\)\z/', $type, $size)!==1 || (int)$size[1]>65535) self::invalid();
            ksort($columns,SORT_STRING); $operation['nullable_columns']=$columns;
            $checks=$operation['replace_checks']??[];
            if (!array_is_list($checks) || $checks===[]) self::invalid();
            $from=[]; $names=[];
            foreach ($checks as &$check) {
                if (!is_array($check) || array_keys($check)!==['from','to'] || !self::expression($check['from'])
                    || !is_array($check['to']) || !array_is_list($check['to']) || $check['to']===[]) self::invalid();
                $identity=SqlCheckExpressionCanonicalizer::canonicalize($check['from']);
                if(isset($from[$identity])) self::invalid(); $from[$identity]=true;
                foreach($check['to'] as $target) {
                    if(!is_array($target) || array_keys($target)!==['name','expression'] || !self::identifier($target['name'])
                        || !self::expression($target['expression']) || isset($names[$target['name']])) self::invalid();
                    $names[$target['name']]=true;
                }
            } unset($check);
            $operation['replace_checks']=$checks;
        } unset($operation);
        return $operations;
    }

    /** Resolves names by expression, preserving every unrelated constraint. */
    public static function statements(PDO $pdo, MigrationScope $scope, array $operations): array
    {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') self::invalid();
        $maria=MySqlServerCapabilities::isMariaDb((string)$pdo->query('SELECT VERSION()')->fetchColumn());
        $statements=[];
        foreach(self::normalize($operations) as $operation) {
            $table=$scope->quotedTable($operation['table'],'mysql');
            $columns=[];
            foreach($pdo->query('SHOW FULL COLUMNS FROM '.$table)->fetchAll(PDO::FETCH_ASSOC) as $row) $columns[$row['Field']]=$row;
            $query=$pdo->prepare('SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,'.($maria?"'YES'":'tc.ENFORCED').' AS ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME '.($maria?'AND cc.TABLE_NAME=tc.TABLE_NAME ':'')."WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME=:table AND tc.CONSTRAINT_TYPE='CHECK'");
            $query->execute(['table'=>$scope->tableName($operation['table'])]);
            $checks=[];
            foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if(strtoupper($row['ENFORCED'])!=='YES') self::invalid();
                $expr=SqlCheckExpressionCanonicalizer::canonicalize($row['CHECK_CLAUSE']);
                $checks[$expr][]=$row['CONSTRAINT_NAME'];
            }
            $clauses=[];
            foreach($operation['replace_checks'] as $check) {
                $old=$checks[SqlCheckExpressionCanonicalizer::canonicalize($check['from'])]??[];
                $new=[];
                foreach($check['to'] as $target) $new[]=$checks[SqlCheckExpressionCanonicalizer::canonicalize($target['expression'])]??[];
                $allNew=count(array_filter($new,static fn(array $names):bool=>count($names)===1))===count($new);
                if($old===[] && $allNew) continue;
                if(count($old)!==1 || count(array_filter($new))!==0) self::invalid();
                $clauses[]=($maria?'DROP CONSTRAINT ':'DROP CHECK ').self::quoteExisting($old[0]);
                foreach($check['to'] as $target) $clauses[]='ADD CONSTRAINT '.$scope->quotedTable($target['name'],'mysql').' CHECK ('.$target['expression'].')';
            }
            foreach($operation['nullable_columns'] as $column=>$type) {
                $row=$columns[$column]??null;
                if(!is_array($row) || strtoupper($row['Type'])!==$type || $row['Default']!==null || $row['Extra']!=='' || $row['Key']!=='') self::invalid();
                if($row['Null']==='YES') continue;
                if($row['Null']!=='NO') self::invalid();
                // Preserve the effective collation; MODIFY otherwise adopts the
                // table default and could silently change an existing column.
                $collation=$row['Collation'];
                if(!is_string($collation)||preg_match('/\A[a-z0-9_]+\z/',$collation)!==1) self::invalid();
                $charset=explode('_',$collation,2)[0];
                $clauses[]='MODIFY COLUMN '.self::quoteExisting($column).' '.$type.' CHARACTER SET '.$charset.' COLLATE '.$collation.' NULL';
            }
            if($clauses!==[]) $statements[]='ALTER TABLE '.$table.' '.implode(', ',$clauses);
        }
        return $statements===[]?['SELECT 1']:$statements;
    }
    private static function identifier(mixed $value): bool { return is_string($value)&&preg_match('/\A[a-z][a-z0-9_]*\z/',$value)===1; }
    private static function expression(mixed $value): bool
    {
        return is_string($value) && strlen($value)<=8192 && preg_match('/\A[a-zA-Z0-9_ ()<>=!,\x27-]+\z/',$value)===1
            && !str_contains($value,'--') && preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|UNION|SLEEP|BENCHMARK)\b/i',$value)!==1
            && preg_match('/\b(?!(?:IN|AND|OR|NOT)\b)[a-z_][a-z0-9_]*\s*\(/i',$value)!==1;
    }
    private static function quoteExisting(string $name): string
    {
        if(strlen($name)>64 || preg_match('/\A[a-zA-Z0-9_$]+\z/',$name)!==1) self::invalid();
        return '`'.$name.'`';
    }
    private static function invalid(): never { throw new InvalidArgumentException('Contrato de ampliación de esquema inválido o estado no reconocido.'); }
}
