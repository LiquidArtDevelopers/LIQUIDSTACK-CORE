<?php
declare(strict_types=1);
namespace App\Core\Modules\WebAdmin;

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationProviderInterface;
use App\Core\Modules\Migrations\MySqlConstraintNames;
use App\Core\WebAdmin\Forms\FormsMigrationVerifier;

/** Forms is intrinsic to WebAdmin, with no Blog or Commerce dependency. */
final class WebAdminFormsMigrationProvider implements MigrationProviderInterface
{
    public const ID='0007_webadmin_forms';
    public static function moduleId(): string { return 'webadmin'; }
    public static function migrations(): iterable
    {
        yield MigrationDefinition::sql(
            id: self::ID,
            description: 'Añade el gestor universal de formularios y sus publicaciones versionadas.',
            statementsByDriver: ['mysql' => self::statements('mysql'), 'sqlite' => self::statements('sqlite')],
            destructive: false,
            transactionalDrivers: ['sqlite'],
            retrySafe: true,
            postconditionVerifier: new FormsMigrationVerifier(),
            mySqlConstraintNames: new MySqlConstraintNames(anonymous: [
                'forms_revs' => ['c_form_revision', 'f_form_def'],
            ])
        );
    }
    public static function statements(string $driver): array
    {
        if(!in_array($driver,['mysql','sqlite'],true))throw new \InvalidArgumentException('Unsupported migration driver.');
        $mysql=$driver==='mysql';$key=$mysql?'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin':'TEXT COLLATE BINARY';$text=$mysql?'LONGTEXT':'TEXT';$integer=$mysql?'BIGINT UNSIGNED':'INTEGER';$uuid=$mysql?'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin':'TEXT COLLATE BINARY';$tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        $out=[
            'CREATE TABLE IF NOT EXISTS {{table:forms_defs}} (form_key '.$key.' NOT NULL PRIMARY KEY,draft_json '.$text.' NOT NULL,published_json '.$text.' NULL,lock_version '.$integer.' NOT NULL CHECK(lock_version > 0),published_revision '.$integer.' NOT NULL CHECK(published_revision >= 0),created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,updated_by '.$uuid.' NOT NULL,CHECK((published_revision=0 AND published_json IS NULL) OR (published_revision>0 AND published_json IS NOT NULL)))'.$tail,
            'CREATE TABLE IF NOT EXISTS {{table:forms_revs}} (form_key '.$key.' NOT NULL,revision '.$integer.' NOT NULL CHECK(revision > 0),definition_json '.$text.' NOT NULL,fingerprint CHAR(64) NOT NULL,published_at VARCHAR(32) NOT NULL,published_by '.$uuid.' NOT NULL,PRIMARY KEY(form_key,revision),FOREIGN KEY(form_key) REFERENCES {{table:forms_defs}}(form_key) ON DELETE RESTRICT)'.$tail,
        ];
        foreach(['view','manage','publish'] as $cap){$code='webadmin.forms.'.$cap;
            $out[]=($mysql?'INSERT IGNORE':'INSERT').' INTO {{table:capabilities}} (module_id,code,label_key,is_delegable) '."SELECT 'webadmin','$code','webadmin.capabilities.forms_$cap',1 WHERE NOT EXISTS(SELECT 1 FROM {{table:capabilities}} WHERE code='$code')";
            $out[]='INSERT INTO {{table:role_capabilities}} (role_id,capability_id) SELECT r.id,c.id FROM {{table:roles}} r CROSS JOIN {{table:capabilities}} c '."WHERE r.code IN ('system_superadmin','site_admin') AND c.code='$code' AND NOT EXISTS(SELECT 1 FROM {{table:role_capabilities}} x WHERE x.role_id=r.id AND x.capability_id=c.id)".($mysql?' ON DUPLICATE KEY UPDATE role_id=VALUES(role_id)':'');
        }
        return $out;
    }
}
