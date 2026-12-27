<?php

declare(strict_types=1);

use App\Models\StudentGroup;
use PHPUnit\Framework\TestCase;

final class StudentGroupModelTest extends TestCase
{
    public function testConstructorSetsAllReadonlyPropertiesForTdAndTp(): void
    {
        $td = new StudentGroup(1, 'TD1', 'TD', null, 'provisional');
        $this->assertSame(1, $td->id);
        $this->assertSame('TD1', $td->name);
        $this->assertSame('TD', $td->type);
        $this->assertNull($td->parent_id);
        $this->assertSame('provisional', $td->status);

        $tp = new StudentGroup(2, 'TP1A — Été', 'TP', 1, 'final');
        $this->assertSame(2, $tp->id);
        $this->assertSame('TP1A — Été', $tp->name);
        $this->assertSame('TP', $tp->type);
        $this->assertSame(1, $tp->parent_id);
        $this->assertSame('final', $tp->status);
    }

    public function testClassIsFinalAndAllPropertiesArePublicReadonly(): void
    {
        $ref = new ReflectionClass(StudentGroup::class);
        $this->assertTrue($ref->isFinal());

        $expected = ['id', 'name', 'type', 'parent_id', 'status'];
        $this->assertSame($expected, array_map(fn(ReflectionProperty $p) => $p->getName(), $ref->getProperties()));

        foreach ($ref->getProperties() as $prop) {
            $this->assertTrue($prop->isPublic(), "La propriété {$prop->getName()} doit être publique");
            $this->assertTrue($prop->isReadOnly(), "La propriété {$prop->getName()} doit être readonly");
        }
    }

    public function testMutatingReadonlyPropertyThrowsError(): void
    {
        $group = new StudentGroup(1, 'TD1', 'TD', null, 'provisional');

        $this->expectException(Error::class);
        /** @phpstan-ignore assign.propertyReadOnly */
        $group->name = 'TD2';
    }

    public function testAcceptsUnvalidatedEdgeCaseStringsInValueObject(): void
    {
        // Le modèle ne réalise aucune validation métier : cela relève du contrôleur / de la base.
        $group = new StudentGroup(0, '<b>"TD"</b>', 'CUSTOM', -5, '');
        $this->assertSame(0, $group->id);
        $this->assertSame('<b>"TD"</b>', $group->name);
        $this->assertSame('CUSTOM', $group->type);
        $this->assertSame(-5, $group->parent_id);
        $this->assertSame('', $group->status);
    }
}
