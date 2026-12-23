<?php
declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationDefinition;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\Migrations\MySqlSchemaWidening;
use App\Core\Modules\WebAdmin\WebAdminCalendarEndMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarMigrationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlSchemaWideningTest extends TestCase
{
    public function testDefinitionIsDestructiveScopedAndHasStableLogicalChecksum():void
    {
        $a=iterator_to_array(WebAdminCalendarEndMigrationProvider::migrations())[0];
        $b=iterator_to_array(WebAdminCalendarEndMigrationProvider::migrations())[0];
        self::assertSame($a->checksum(),$b->checksum());self::assertTrue($a->isDestructive());self::assertTrue($a->isRetrySafe());
        self::assertTrue($a->isTransactionalFor('sqlite'));self::assertFalse($a->isTransactionalFor('mysql'));
        self::assertSame(['0006_webadmin_calendar','0007_webadmin_forms'],$a->supersededPostconditionIds());
        self::assertTrue($a->runtimeContractIsValidFor('mysql',MigrationScope::forTablePrefix('webadmin','wa_')));
        $this->expectException(InvalidArgumentException::class);$a->statementsFor('mysql',MigrationScope::forTablePrefix('webadmin','wa_'));
    }
    public function testUnscopedArbitrarySqlAndExpressionsCannotEnterTheDeclarativeContract():void
    {
        $base=WebAdminCalendarEndMigrationProvider::mySqlOperations();
        $cases=[];
        $bad=$base;$bad[0]['table']='other.table';$cases[]=$bad;
        $bad=$base;$bad[0]['nullable_columns']['ends_at']='TEXT';$cases[]=$bad;
        $bad=$base;$bad[0]['nullable_columns']['ends_at']='VARCHAR(99999)';$cases[]=$bad;
        $bad=$base;$bad[0]['replace_checks'][0]['from']='ends_at > starts_at; DROP TABLE x';$cases[]=$bad;
        $bad=$base;$bad[0]['replace_checks'][0]['to'][0]['expression']='SLEEP(10) = 0';$cases[]=$bad;
        $bad=$base;$bad[0]['sql']='DELETE FROM users';$cases[]=$bad;
        $bad=$base;$bad[0]['replace_checks'][0]['to'][0]['name']='unscoped.name';$cases[]=$bad;
        $bad=$base;$bad[]=$bad[0];$cases[]=$bad;
        foreach($cases as $case){try{MySqlSchemaWidening::normalize($case);self::fail('Invalid contract accepted');}catch(InvalidArgumentException){self::assertTrue(true);}}
    }
    public function testHistoricalCalendarChecksumAndSqlStayOnOriginalSchema():void
    {
        $old=iterator_to_array(WebAdminCalendarMigrationProvider::migrations())[0];
        self::assertSame('webadmin-calendar-v1',$old->postconditionVerifier()?->contractVersion());
        self::assertSame([], $old->supersededPostconditionIds());
        self::assertFalse($old->isDestructive());
        self::assertStringContainsString('ends_at VARCHAR(32) NOT NULL',implode("\n",WebAdminCalendarMigrationProvider::statements('mysql')));
        self::assertStringContainsString('CHECK(ends_at > starts_at)',implode("\n",WebAdminCalendarMigrationProvider::statements('sqlite')));
        $new=iterator_to_array(WebAdminCalendarEndMigrationProvider::migrations())[0];self::assertNotSame($old->checksum(),$new->checksum());
    }
}
