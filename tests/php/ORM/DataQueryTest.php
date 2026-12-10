<?php

namespace SilverStripe\ORM\Tests;

use SilverStripe\ORM\DataQuery;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\ORM\Tests\DataQueryTest\AugmentSQLExtension;
use SilverStripe\ORM\Tests\DataQueryTest\ObjectC;
use SilverStripe\ORM\Tests\DataQueryTest\ObjectE;
use SilverStripe\Security\Member;
use SilverStripe\ORM\Tests\DataQueryTest\DataQueryTestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use SilverStripe\Dev\Exceptions\ExpectedErrorException;
use SilverStripe\Dev\Exceptions\ExpectedWarningException;
use SilverStripe\Versioned\Versioned;

class DataQueryTest extends SapphireTest
{
    protected static $fixture_file = 'DataQueryTest.yml';

    protected static $extra_dataobjects = [
        DataQueryTest\DataObjectAddsToQuery::class,
        DataQueryTest\DateAndPriceObject::class,
        DataQueryTest\ObjectA::class,
        DataQueryTest\ObjectB::class,
        DataQueryTest\ObjectC::class,
        DataQueryTest\ObjectD::class,
        DataQueryTest\ObjectE::class,
        DataQueryTest\ObjectF::class,
        DataQueryTest\ObjectG::class,
        DataQueryTest\ObjectH::class,
        DataQueryTest\ObjectI::class,
        DataQueryTest\ObjectJ::class,
        DataQueryTest\ObjectK::class,
        DataQueryTest\ObjectHasMultiRelationalHasOne::class,
        DataQueryTest\ObjectHasMultiRelationalHasMany::class,
        DataQueryTest\DuplicateFieldBase::class,
        DataQueryTest\DuplicateFieldParent::class,
        DataQueryTest\DuplicateFieldChild::class,
        DataQueryTest\DuplicateFieldSibling::class,
        DataQueryTest\VersionedDuplicateFieldBase::class,
        DataQueryTest\VersionedDuplicateFieldParent::class,
        DataQueryTest\VersionedDuplicateFieldChild::class,
        SQLSelectTest\CteRecursiveObject::class,
        SQLSelectTest\TestObject::class,
        SQLSelectTest\TestBase::class,
        SQLSelectTest\TestChild::class,
    ];

    public function testSortByJoinedFieldRetainsSourceInformation()
    {
        $bar = new DataQueryTest\ObjectC();
        $bar->Title = "Bar";
        $bar->write();

        $foo = new DataQueryTest\ObjectB();
        $foo->Title = "Foo";
        $foo->TestC = $bar->ID;
        $foo->write();

        $query = new DataQuery(DataQueryTest\ObjectB::class);
        $result = $query->leftJoin(
            'DataQueryTest_C',
            "\"DataQueryTest_B\".\"TestCID\" = \"DataQueryTest_B\".\"ID\""
        )->sort('"DataQueryTest_B"."Title"', 'ASC');

        $result = $result->execute()->record();
        $this->assertEquals('Foo', $result['Title']);
    }

    public static function provideJoins()
    {
        return [
            [
                'joinMethod' => 'innerJoin',
                'joinType' => 'INNER',
            ],
            [
                'joinMethod' => 'leftJoin',
                'joinType' => 'LEFT',
            ],
            [
                'joinMethod' => 'rightJoin',
                'joinType' => 'RIGHT',
            ],
        ];
    }

    #[DataProvider('provideJoins')]
    public function testJoins($joinMethod, $joinType)
    {
        $dq = new DataQuery(Member::class);
        $dq->$joinMethod("Group_Members", "\"Group_Members\".\"MemberID\" = \"Member\".\"ID\"");
        $this->assertSQLContains(
            "$joinType JOIN \"Group_Members\" ON \"Group_Members\".\"MemberID\" = \"Member\".\"ID\"",
            $dq->sql($parameters)
        );
    }

    public function testApplyRelation()
    {
        // Test applyRelation with two has_ones pointing to the same class
        $dq = new DataQuery(DataQueryTest\ObjectB::class);
        $dq->applyRelation('TestC');
        $this->assertTrue($dq->query()->isJoinedTo('testc_DataQueryTest_C'));
        $this->assertStringContainsString('"testc_DataQueryTest_C"."ID" = "DataQueryTest_B"."TestCID"', $dq->sql());

        $dq = new DataQuery(DataQueryTest\ObjectB::class);
        $dq->applyRelation('TestCTwo');
        $this->assertTrue($dq->query()->isJoinedTo('testctwo_DataQueryTest_C'));
        $this->assertStringContainsString('"testctwo_DataQueryTest_C"."ID" = "DataQueryTest_B"."TestCTwoID"', $dq->sql());
    }

    #[DataProvider('provideApplyRelationMultiRelational')]
    public function testApplyRelationMultiRelational(string $relation): void
    {
        $dq = new DataQuery(DataQueryTest\ObjectHasMultiRelationalHasMany::class);
        $dq->applyRelation($relation);
        $joinAlias = strtolower($relation) . '_DataQueryTest_ObjectHasMultiRelationalHasOne';
        $joinAliasWithQuotes = '"' . $joinAlias . '"';
        $this->assertTrue($dq->query()->isJoinedTo($joinAlias));
        $this->assertStringContainsString($joinAliasWithQuotes . '."MultiRelationalID" = "DataQueryTest_ObjectHasMultiRelationalHasMany"."ID"', $dq->sql());
        $this->assertStringContainsString($joinAliasWithQuotes . '."MultiRelationalRelation" = ' . $relation, $dq->sql());
        $this->assertStringContainsString($joinAliasWithQuotes . '."MultiRelationalClass" = "DataQueryTest_ObjectHasMultiRelationalHasMany"."ClassName"', $dq->sql());
    }

    public static function provideApplyRelationMultiRelational(): array
    {
        return [
            'relation1' => [
                'relation' => 'MultiRelational1',
            ],
            'relation2' => [
                'relation' => 'MultiRelational2',
            ],
        ];
    }

    public function testApplyRelationDeepInheritance()
    {
        //test has_one relation
        $newDQ = new DataQuery(DataQueryTest\ObjectE::class);
        //apply a relation to a relation from an ancestor class
        $newDQ->applyRelation('TestA');
        $this->assertTrue($newDQ->query()->isJoinedTo('DataQueryTest_C'));
        $this->assertStringContainsString('"testa_DataQueryTest_A"."ID" = "DataQueryTest_C"."TestAID"', $newDQ->sql($params));

        //test many_many relation

        //test many_many with separate inheritance
        $newDQ = new DataQuery(DataQueryTest\ObjectC::class);
        $baseDBTable = DataObject::getSchema()->baseDataTable(DataQueryTest\ObjectC::class);
        $newDQ->applyRelation('ManyTestAs');
        //check we are "joined" to the DataObject's table (there is no distinction between FROM or JOIN clauses)
        $this->assertTrue($newDQ->query()->isJoinedTo($baseDBTable));
        //check we are explicitly selecting "FROM" the DO's table
        $this->assertStringContainsString("FROM \"$baseDBTable\"", $newDQ->sql());

        //test many_many with shared inheritance
        $newDQ = new DataQuery(DataQueryTest\ObjectE::class);
        $baseDBTable = DataObject::getSchema()->baseDataTable(DataQueryTest\ObjectE::class);
        //check we are "joined" to the DataObject's table (there is no distinction between FROM or JOIN clauses)
        $this->assertTrue($newDQ->query()->isJoinedTo($baseDBTable));
        //check we are explicitly selecting "FROM" the DO's table
        $this->assertStringContainsString("FROM \"$baseDBTable\"", $newDQ->sql(), 'The FROM clause is missing from the query');
        $newDQ->applyRelation('ManyTestGs');
        //confirm we are still joined to the base table
        $this->assertTrue($newDQ->query()->isJoinedTo($baseDBTable));
        //double check it is the "FROM" clause
        $this->assertStringContainsString("FROM \"$baseDBTable\"", $newDQ->sql(), 'The FROM clause has been removed from the query');
        //another (potentially less crude check) for checking "FROM" clause
        $fromTables = $newDQ->query()->getFrom();
        $this->assertEquals('"' . $baseDBTable . '"', $fromTables[$baseDBTable]);
    }

    public function testRelationReturn()
    {
        $dq = new DataQuery(DataQueryTest\ObjectC::class);
        $this->assertEquals(
            DataQueryTest\ObjectA::class,
            $dq->applyRelation('TestA'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
        $this->assertEquals(
            DataQueryTest\ObjectA::class,
            $dq->applyRelation('TestAs'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
        $this->assertEquals(
            DataQueryTest\ObjectA::class,
            $dq->applyRelation('ManyTestAs'),
            'DataQuery::applyRelation should return the name of the related object.'
        );

        $this->assertEquals(
            DataQueryTest\ObjectB::class,
            $dq->applyRelation('TestB'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
        $this->assertEquals(
            DataQueryTest\ObjectB::class,
            $dq->applyRelation('TestBs'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
        $this->assertEquals(
            DataQueryTest\ObjectB::class,
            $dq->applyRelation('ManyTestBs'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
        $newDQ = new DataQuery(DataQueryTest\ObjectE::class);
        $this->assertEquals(
            DataQueryTest\ObjectA::class,
            $newDQ->applyRelation('TestA'),
            'DataQuery::applyRelation should return the name of the related object.'
        );
    }

    public function testRelationOrderWithCustomJoin()
    {
        $dataQuery = new DataQuery(DataQueryTest\ObjectB::class);
        $dataQuery->innerJoin('DataQueryTest_D', '"DataQueryTest_D"."RelationID" = "DataQueryTest_B"."ID"');
        $dataQuery->execute();
        $this->assertTrue(true);
    }

    public static function provideFieldCollision()
    {
        return [
            'allow collisions' => [true],
            'disallow collisions' => [false],
        ];
    }

    #[DataProvider('provideFieldCollision')]
    public function testFieldCollision($allowCollisions)
    {
        $this->enableErrorHandler();
        $dataQuery = new DataQuery(DataQueryTest\ObjectB::class);
        $dataQuery->selectField('COALESCE(NULL, 1) AS "Title"');
        $dataQuery->setAllowCollidingFieldStatements($allowCollisions);

        if ($allowCollisions) {
            $this->assertSQLContains('THEN "DataQueryTest_B"."Title" WHEN COALESCE(NULL, 1) AS "Title" IS NOT NULL THEN COALESCE(NULL, 1) AS "Title" ELSE NULL END AS "Title"', $dataQuery->sql());
        } else {
            $this->expectException(ExpectedWarningException::class);
            $this->expectExceptionMessageMatches('/^Bad collision item /');
        }

        $dataQuery->getFinalisedQuery();
    }

    public function testColumnDeclaredByAncestorIsSelectedFromAncestorTable(): void
    {
        $columns = [
            'Name',
            'IsActive',
            'IsFeatured',
            'PriceAmount',
            'PriceCurrency',
            'RelatedID',
            'OwnerID',
            'OwnerClass',
        ];
        $queries = [
            // Joins the tables of the class and its ancestors
            'the whole record' => (new DataQuery(DataQueryTest\DuplicateFieldChild::class))->getFinalisedQuery(),
            // Also joins the tables of subclasses, as lazy loading does
            'specific columns' => (new DataQuery(DataQueryTest\DuplicateFieldParent::class))
                ->getFinalisedQuery($columns),
        ];
        foreach ($queries as $selecting => $query) {
            $select = $query->getSelect();
            foreach ($columns as $column) {
                $this->assertSame(
                    '"DataQueryTest_DuplicateFieldParent"."' . $column . '"',
                    $select[$column],
                    "Selecting $selecting should select $column from the parent's table"
                );
            }
        }
    }

    public function testColumnDeclaredByAncestorIsReadFromAncestorTable(): void
    {
        $related = new DataQueryTest\ObjectC();
        $related->write();
        $record = new DataQueryTest\DuplicateFieldChild([
            'Name' => 'Parent value',
            'IsActive' => true,
            'IsFeatured' => true,
            'PriceAmount' => 10,
            'PriceCurrency' => 'NZD',
            'RelatedID' => $related->ID,
            'OwnerID' => $related->ID,
            'OwnerClass' => DataQueryTest\ObjectC::class,
        ]);
        $record->write();

        // Writes go to both tables, so change the subclass table's copy to show which one is read
        SQLUpdate::create(
            '"DataQueryTest_DuplicateFieldChild"',
            [
                '"Name"' => 'Not read',
                '"IsActive"' => 0,
                '"IsFeatured"' => 0,
                '"PriceAmount"' => 99,
                '"PriceCurrency"' => 'XXX',
                '"RelatedID"' => 0,
                '"OwnerID"' => 0,
                '"OwnerClass"' => null,
            ],
            ['"ID"' => $record->ID]
        )->execute();

        $loadedRecords = [
            'loaded as its own class' => DataQueryTest\DuplicateFieldChild::get()->byID($record->ID),
            'loaded as its parent class' => DataQueryTest\DuplicateFieldParent::get()->byID($record->ID),
            // The fields from the parent's table are lazy loaded
            'loaded as its base class' => DataQueryTest\DuplicateFieldBase::get()->byID($record->ID),
        ];
        foreach ($loadedRecords as $how => $loaded) {
            $this->assertSame('Parent value', $loaded->Name, "$how: Name");
            $this->assertEquals(true, $loaded->IsActive, "$how: IsActive");
            $this->assertEquals(true, $loaded->IsFeatured, "$how: IsFeatured");
            $this->assertEquals(10, (float) $loaded->PriceAmount, "$how: PriceAmount");
            $this->assertSame('NZD', $loaded->PriceCurrency, "$how: PriceCurrency");
            $this->assertEquals($related->ID, $loaded->RelatedID, "$how: RelatedID");
            $this->assertEquals($related->ID, $loaded->OwnerID, "$how: OwnerID");
            $this->assertSame(DataQueryTest\ObjectC::class, $loaded->OwnerClass, "$how: OwnerClass");
        }
        $this->assertSame(['Parent value'], DataQueryTest\DuplicateFieldParent::get()->column('Name'));
    }

    /**
     * MariaDB types a CASE over a Boolean column as DECIMAL, which is returned as a float and fails validation.
     * See https://github.com/silverstripe/silverstripe-framework/issues/11930
     */
    public function testBooleanDeclaredByAncestorIsValid(): void
    {
        $record = new DataQueryTest\DuplicateFieldChild(['IsActive' => true]);
        $record->write();

        $loadedRecords = [
            'loaded as its own class' => DataQueryTest\DuplicateFieldChild::get()->byID($record->ID),
            'loaded as its base class' => DataQueryTest\DuplicateFieldBase::get()->byID($record->ID),
        ];
        foreach ($loadedRecords as $how => $loaded) {
            $this->assertIsNotFloat($loaded->IsActive, "$how: IsActive");
            $result = $loaded->validate();
            $this->assertTrue($result->isValid(), "$how: " . print_r($result->getMessages(), true));
        }
    }

    public function testSiblingSubclassesWithSameColumnReadTheirOwnColumn(): void
    {
        $parent = new DataQueryTest\DuplicateFieldParent(['Name' => 'Parent']);
        $parent->write();
        $child = new DataQueryTest\DuplicateFieldChild(['Name' => 'Child']);
        $child->write();
        $sibling = new DataQueryTest\DuplicateFieldSibling(['Name' => 'Sibling']);
        $sibling->write();
        SQLUpdate::create(
            '"DataQueryTest_DuplicateFieldChild"',
            ['"Name"' => 'Not read'],
            ['"ID"' => $child->ID]
        )->execute();

        // Each sibling's table is still selected through a CASE on ClassName,
        // but the child's table is not, as its parent's table has the same column
        $select = (new DataQuery(DataQueryTest\DuplicateFieldBase::class))->getFinalisedQuery(['Name'])->getSelect();
        $this->assertStringStartsWith('CASE WHEN', $select['Name']);
        $this->assertStringContainsString('THEN "DataQueryTest_DuplicateFieldParent"."Name"', $select['Name']);
        $this->assertStringContainsString('THEN "DataQueryTest_DuplicateFieldSibling"."Name"', $select['Name']);
        $this->assertStringNotContainsString('DataQueryTest_DuplicateFieldChild', $select['Name']);

        $this->assertSame(
            ['Parent', 'Child', 'Sibling'],
            DataQueryTest\DuplicateFieldBase::get()->sort('ID')->column('Name')
        );
    }

    public function testColumnDeclaredByAncestorIsReadFromAncestorTableWithVersioned(): void
    {
        $record = new DataQueryTest\VersionedDuplicateFieldChild([
            'Name' => 'Published',
            'IsActive' => false,
            'PriceAmount' => 10,
            'PriceCurrency' => 'NZD',
        ]);
        $record->write();
        $record->publishSingle();
        $publishedVersion = $record->Version;
        $record->update([
            'Name' => 'Draft',
            'IsActive' => true,
            'PriceAmount' => 20,
            'PriceCurrency' => 'AUD',
        ]);
        $record->write();
        $draftVersion = $record->Version;

        // Writes go to both tables, so change the subclass tables' copies to show which ones are read
        foreach (['' => 'ID', '_Live' => 'ID', '_Versions' => 'RecordID'] as $suffix => $idColumn) {
            SQLUpdate::create(
                '"DataQueryTest_VersionedDuplicateFieldChild' . $suffix . '"',
                [
                    '"Name"' => 'Not read',
                    '"IsActive"' => ['CASE WHEN "IsActive" = 1 THEN 0 ELSE 1 END' => []],
                    '"PriceAmount"' => 99,
                    '"PriceCurrency"' => 'XXX',
                ],
                ['"' . $idColumn . '"' => $record->ID]
            )->execute();
        }

        $childClass = DataQueryTest\VersionedDuplicateFieldChild::class;
        $baseClass = DataQueryTest\VersionedDuplicateFieldBase::class;

        // Versioned renames the tables in the query to their live versions when the SQL is generated
        $liveSQL = Versioned::get_by_stage($childClass, Versioned::LIVE)->sql();
        $this->assertStringContainsString('"DataQueryTest_VersionedDuplicateFieldParent_Live"."IsActive"', $liveSQL);
        $this->assertStringNotContainsString('"DataQueryTest_VersionedDuplicateFieldChild_Live"."IsActive"', $liveSQL);

        $expected = [
            $publishedVersion => ['Published', false, 10, 'NZD'],
            $draftVersion => ['Draft', true, 20, 'AUD'],
        ];
        $loadedRecords = [
            'draft' => [
                $draftVersion,
                Versioned::get_by_stage($childClass, Versioned::DRAFT)->byID($record->ID),
            ],
            'draft, loaded as its base class' => [
                $draftVersion,
                Versioned::get_by_stage($baseClass, Versioned::DRAFT)->byID($record->ID),
            ],
            'live' => [
                $publishedVersion,
                Versioned::get_by_stage($childClass, Versioned::LIVE)->byID($record->ID),
            ],
            'live, loaded as its base class' => [
                $publishedVersion,
                Versioned::get_by_stage($baseClass, Versioned::LIVE)->byID($record->ID),
            ],
            'published version' => [
                $publishedVersion,
                Versioned::get_version($childClass, $record->ID, $publishedVersion),
            ],
            'draft version' => [
                $draftVersion,
                Versioned::get_version($childClass, $record->ID, $draftVersion),
            ],
        ];
        foreach ($loadedRecords as $how => [$version, $loaded]) {
            [$name, $isActive, $priceAmount, $priceCurrency] = $expected[$version];
            $this->assertSame($name, $loaded->Name, "$how: Name");
            $this->assertEquals($isActive, $loaded->IsActive, "$how: IsActive");
            $this->assertIsNotFloat($loaded->IsActive, "$how: IsActive");
            $this->assertEquals($priceAmount, (float) $loaded->PriceAmount, "$how: PriceAmount");
            $this->assertSame($priceCurrency, $loaded->PriceCurrency, "$how: PriceCurrency");
        }
    }

    public function testDisjunctiveGroup()
    {
        $dq = new DataQuery(DataQueryTest\ObjectA::class);

        $dq->where('DataQueryTest_A.ID = 2');
        $subDq = $dq->disjunctiveGroup();
        $subDq->where('DataQueryTest_A.Name = \'John\'');
        $subDq->where('DataQueryTest_A.Name = \'Bob\'');

        $this->assertSQLContains(
            "WHERE (DataQueryTest_A.ID = 2) AND ((DataQueryTest_A.Name = 'John') OR (DataQueryTest_A.Name = 'Bob'))",
            $dq->sql($parameters)
        );
    }

    public function testConjunctiveGroup()
    {
        $dq = new DataQuery(DataQueryTest\ObjectA::class);

        $dq->where('DataQueryTest_A.ID = 2');
        $subDq = $dq->conjunctiveGroup();
        $subDq->where('DataQueryTest_A.Name = \'John\'');
        $subDq->where('DataQueryTest_A.Name = \'Bob\'');

        $this->assertSQLContains(
            "WHERE (DataQueryTest_A.ID = 2) AND ((DataQueryTest_A.Name = 'John') AND (DataQueryTest_A.Name = 'Bob'))",
            $dq->sql($parameters)
        );
    }

    public function testNestedGroups()
    {
        $dq = new DataQuery(DataQueryTest\ObjectA::class);

        $dq->where('DataQueryTest_A.ID = 2');
        $subDq = $dq->disjunctiveGroup();
        $subDq->where('DataQueryTest_A.Name = \'John\'');
        $subSubDq = $subDq->conjunctiveGroup();
        $subSubDq->where('DataQueryTest_A.Age = 18');
        $subSubDq->where('DataQueryTest_A.Age = 50');
        $subDq->where('DataQueryTest_A.Name = \'Bob\'');

        $this->assertSQLContains(
            "WHERE (DataQueryTest_A.ID = 2) AND ((DataQueryTest_A.Name = 'John') OR ((DataQueryTest_A.Age = 18) "
                . "AND (DataQueryTest_A.Age = 50)) OR (DataQueryTest_A.Name = 'Bob'))",
            $dq->sql($parameters)
        );
    }

    public function testEmptySubgroup()
    {
        $dq = new DataQuery(DataQueryTest\ObjectA::class);
        $dq->conjunctiveGroup();

        // Empty groups should have no where condition at all
        $this->assertSQLNotContains('WHERE', $dq->sql($parameters));
    }

    public function testSubgroupHandoff()
    {
        $dq = new DataQuery(DataQueryTest\ObjectA::class);
        $subDq = $dq->disjunctiveGroup();

        $orgDq = clone $dq;

        $subDq->sort('"DataQueryTest_A"."Name"');
        $orgDq->sort('"DataQueryTest_A"."Name"');

        $this->assertSQLEquals($dq->sql($parameters), $orgDq->sql($parameters));

        $subDq->limit(5, 7);
        $orgDq->limit(5, 7);

        $this->assertSQLEquals($dq->sql($parameters), $orgDq->sql($parameters));
    }

    public function testOrderByMultiple()
    {
        $dq = new DataQuery(SQLSelectTest\TestObject::class);
        $dq = $dq->sort('"Name" ASC, MID("Name", 8, 1) DESC');
        $this->assertStringContainsString(
            'ORDER BY "SQLSelectTest_DO"."Name" ASC, "_SortColumn0" DESC',
            $dq->sql($parameters)
        );
    }

    public function testDefaultSort()
    {
        $query = new DataQuery(DataQueryTest\ObjectE::class);
        $result = $query->column('Title');
        $this->assertEquals(['First', 'Second', 'Last'], $result);
    }

    public function testDistinct()
    {
        $query = new DataQuery(DataQueryTest\ObjectE::class);
        $this->assertStringContainsString('SELECT DISTINCT', $query->sql($params), 'Query is set as distinct by default');

        $query = $query->distinct(false);
        $this->assertStringNotContainsString('SELECT DISTINCT', $query->sql($params), 'Query does not contain distinct');

        $query = $query->distinct(true);
        $this->assertStringContainsString('SELECT DISTINCT', $query->sql($params), 'Query contains distinct');
    }

    public function testComparisonClauseInt()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"SortOrder\") VALUES (2)");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"SortOrder"', '2'));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find SortOrder");
        static::resetDBSchema(true);
    }

    public function testComparisonClauseDateFull()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"MyDate\") VALUES ('1988-03-04 06:30')");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"MyDate"', '1988-03-04%'));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find MyDate");
        static::resetDBSchema(true);
    }

    public function testSurrogateFieldSort()
    {
        $query = new DataQuery(DataQueryTest\ObjectE::class);
        $query->sort(
            sprintf(
                '(case when "Title" = %s then 1 else 0 end)',
                DB::get_conn()->quoteString('Second')
            ),
            'DESC',
            true
        );
        $query->sort('SortOrder', 'ASC', false);
        $query->sort(
            sprintf(
                '(case when "Title" = %s then 0 else 1 end)',
                DB::get_conn()->quoteString('Fourth')
            ),
            'DESC',
            false
        );
        $this->assertEquals(
            $query->execute()->column('Title'),
            $query->column('Title')
        );
    }

    public function testCustomFieldWithAliasSort()
    {
        $query = new DataQuery(DataQueryTest\ObjectE::class);
        $query->selectField(sprintf(
            '(case when "Title" = %s then 1 else 0 end)',
            DB::get_conn()->quoteString('Second')
        ), 'CustomColumn');
        $query->sort('CustomColumn', 'DESC', true);
        $query->sort('SortOrder', 'ASC', false);
        $this->assertEquals(
            ['Second', 'First', 'Last'],
            $query->column('Title')
        );
    }

    public function testComparisonClauseDateStartsWith()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"MyDate\") VALUES ('1988-03-04 06:30')");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"MyDate"', '1988%'));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find MyDate");
        static::resetDBSchema(true);
    }

    public function testComparisonClauseDateStartsPartial()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"MyDate\") VALUES ('1988-03-04 06:30')");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"MyDate"', '%03-04%'));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find MyDate");
        static::resetDBSchema(true);
    }

    public function testComparisonClauseTextCaseInsensitive()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"MyString\") VALUES ('HelloWorld')");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"MyString"', 'helloworld'));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find MyString");
        static::resetDBSchema(true);
    }

    public function testComparisonClauseTextCaseSensitive()
    {
        DB::query("INSERT INTO \"DataQueryTest_F\" (\"MyString\") VALUES ('HelloWorld')");
        $query = new DataQuery(DataQueryTest\ObjectF::class);
        $query->where(DB::get_conn()->comparisonClause('"MyString"', 'HelloWorld', false, false, true));
        $this->assertGreaterThan(0, $query->count(), "Couldn't find MyString");

        $query2 = new DataQuery(DataQueryTest\ObjectF::class);
        $query2->where(DB::get_conn()->comparisonClause('"MyString"', 'helloworld', false, false, true));
        $this->assertEquals(0, $query2->count(), "Found mystring. Shouldn't be able too.");
        static::resetDBSchema(true);
    }

    public function testFinalisedQueryCallsAddToQuery()
    {
        // Including filter on parent table only doesn't pull in second
        $query = new DataQuery(DataQueryTest\DataObjectAddsToQuery::class);
        $result = $query->getFinalisedQuery();
        // The `DBFieldAddsToQuery` test field adds a new field to the select query
        $this->assertArrayHasKey('FieldTwo2', $result->getSelect());
        $this->assertSame('"DataQueryTest_AddsToQuery"."FieldTwo"', $result->getSelect()['FieldTwo2']);
    }

    /**
     * Tests that getFinalisedQuery can include all tables
     */
    public function testFinalisedQueryCanIncludeAllTables()
    {
        // Including filter on parent table only doesn't pull in second
        $query = new DataQuery(DataQueryTest\ObjectC::class);
        $query->sort('"SortOrder"');
        $query->where(
            [
                '"DataQueryTest_C"."Title" = ?' => ['First']
            ]
        );
        $result = $query->getFinalisedQuery(['Title']);
        $from = $result->getFrom();
        $this->assertContains('DataQueryTest_C', array_keys($from ?? []));
        $this->assertNotContains('DataQueryTest_E', array_keys($from ?? []));

        // Including filter on sub-table requires it
        $query = new DataQuery(DataQueryTest\ObjectC::class);
        $query->sort('"SortOrder"');
        $query->where(
            ['"DataQueryTest_C"."Title" = ? OR "DataQueryTest_E"."SortOrder" > ?' => ['First', 2]]
        );
        $result = $query->getFinalisedQuery(['Title']);
        $from = $result->getFrom();

        // Check that including "SortOrder" prompted inclusion of DataQueryTest_E table
        $this->assertContains('DataQueryTest_C', array_keys($from ?? []));
        $this->assertContains('DataQueryTest_E', array_keys($from ?? []));
        $arrayResult = iterator_to_array($result->execute());
        $first = array_shift($arrayResult);
        $this->assertNotNull($first);
        $this->assertEquals('First', $first['Title']);
        $second = array_shift($arrayResult);
        $this->assertNotNull($second);
        $this->assertEquals('Last', $second['Title']);
        $this->assertEmpty(array_shift($arrayResult));
    }

    public static function provideFinalisedQueryResolvesSortColumns(): array
    {
        return [
            'missing field' => [
                'selectField' => '',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT "DataQueryTest_C"."Title" FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'missing field (fully qualified sort)' => [
                'selectField' => '',
                'sortField' => '"DataQueryTest_C"."Title"',
                'expectedSQL' => 'SELECT DISTINCT "DataQueryTest_C"."Title" AS "_SortColumn0" FROM "DataQueryTest_C" ORDER BY "_SortColumn0" ASC',
            ],
            'select field alone' => [
                'selectField' => 'Title',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT Title FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'select field alone (ANSI quotes)' => [
                'selectField' => '"Title"',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT "Title" FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'select field with table' => [
                'selectField' => 'DataQueryTest_C.Title',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT DataQueryTest_C.Title AS "Title" FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'select field with table (ANSI quotes)' => [
                'selectField' => '"DataQueryTest_C"."Title"',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT "DataQueryTest_C"."Title" FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'select field with table (ANSI quotes, fully qualified table)' => [
                'selectField' => '"DataQueryTest_C"."Title"',
                'sortField' => '"DataQueryTest_C"."Title"',
                'expectedSQL' => 'SELECT DISTINCT "DataQueryTest_C"."Title" FROM "DataQueryTest_C" ORDER BY "DataQueryTest_C"."Title" ASC',
            ],
            'case statement' => [
                'selectField' => 'CASE WHEN "DataQueryTest_C"."ID" IS NOT NULL THEN "DataQueryTest_C"."Title" ELSE \'this value\' END',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT CASE WHEN "DataQueryTest_C"."ID" IS NOT NULL THEN "DataQueryTest_C"."Title" ELSE \'this value\' END AS "Title"'
                    . ' FROM "DataQueryTest_C" ORDER BY "Title" ASC',
            ],
            'SQL function call' => [
                'selectField' => 'CONCAT("DataQueryTest_C"."Title",\'something\')',
                'sortField' => 'Title',
                'expectedSQL' => 'SELECT DISTINCT CONCAT("DataQueryTest_C"."Title",\'something\') AS "Title" FROM "DataQueryTest_C" ORDER BY "Title" ASC',
            ],
            'SQL function call (fully qualified sort)' => [
                'selectField' => 'CONCAT("DataQueryTest_C"."Title",\'something\')',
                'sortField' => '"DataQueryTest_C"."Title"',
                'expectedSQL' => 'SELECT DISTINCT CONCAT("DataQueryTest_C"."Title",\'something\') AS "Title", "DataQueryTest_C"."Title" AS "_SortColumn0" FROM "DataQueryTest_C" ORDER BY "_SortColumn0" ASC',
            ],
        ];
    }

    /**
     * See also testCustomFieldWithAliasSort
     */
    #[DataProvider('provideFinalisedQueryResolvesSortColumns')]
    public function testFinalisedQueryResolvesSortColumns(string $selectField, string $sortField, string $expectedSQL): void
    {
        ObjectC::add_extension(AugmentSQLExtension::class);
        AugmentSQLExtension::setAugmentCallback(function (SQLSelect $select) use ($selectField) {
            if ($selectField) {
                $select->selectField($selectField, 'Title');
            } else {
                $selectFields = $select->getSelect();
                unset($selectFields['Title']);
                $select->setSelect($selectFields);
            }
        });
        $query = new DataQuery(DataQueryTest\ObjectC::class);
        $query->sort($sortField);
        $finalisedQuery = $query->getFinalisedQuery();

        // Remove unnecessary fields so the expected SQL can be more succinct
        $selectFields = $finalisedQuery->getSelect();
        unset($selectFields['RecordClassName']);
        unset($selectFields['ClassName']);
        unset($selectFields['LastEdited']);
        unset($selectFields['Created']);
        unset($selectFields['ID']);
        unset($selectFields['TestAID']);
        unset($selectFields['TestBID']);
        $finalisedQuery->setSelect($selectFields);

        // Normalise whitespace to a single space
        $sql = preg_replace('/\s{2,}/', ' ', $finalisedQuery->sql());
        $this->assertSame($expectedSQL, $sql);
    }

    public function testColumnReturnsAllValues()
    {
        $first = new DataQueryTest\ObjectA();
        $first->Name = 'Bar';
        $first->write();

        $second = new DataQueryTest\ObjectA();
        $second->Name = 'Foo';
        $second->write();

        $third = new DataQueryTest\ObjectA();
        $third->Name = 'Bar';
        $third->write();

        $result = DataQueryTest\ObjectA::get()->column('Name');
        $this->assertEquals(['Bar', 'Foo', 'Bar'], $result);
    }

    public function testColumnUniqueReturnsAllValues()
    {
        $first = new DataQueryTest\ObjectA();
        $first->Name = 'Bar';
        $first->write();

        $second = new DataQueryTest\ObjectA();
        $second->Name = 'Foo';
        $second->write();

        $third = new DataQueryTest\ObjectA();
        $third->Name = 'Bar';
        $third->write();

        $result = DataQueryTest\ObjectA::get()->columnUnique('Name');
        $this->assertCount(2, $result);
        $this->assertContains('Bar', $result);
        $this->assertContains('Foo', $result);
    }

    /**
     * Tests that sorting against multiple relationships is working
     */
    public function testMultipleRelationSort()
    {
        $query = new DataQuery(DataQueryTest\ObjectH::class);
        $query->applyRelation('ManyTestEs');
        $query->applyRelation('ManyTestIs');
        $query->sort([
            '"manytestes_DataQueryTest_E"."SortOrder"',
            '"manytestis_DataQueryTest_I"."SortOrder"',
            '"SortOrder"',
        ]);

        $titles = $query->column('Name');

        $this->assertEquals('First', $titles[0]);
        $this->assertEquals('Second', $titles[1]);
        $this->assertEquals('Last', $titles[2]);
    }

    public function testExistsCreatesFunctionalQueries()
    {
        $this->assertTrue(
            ObjectE::get()->exists(),
            'Query for ObjectE exists because there\'s more than 1 record'
        );
        $this->assertFalse(
            ObjectE::get()->where(['"Title" = ?' => 'Foo'])->exists(),
            'Query for ObjectE with Title Foo does NOT exists because there\'s no matching record'
        );
        $this->assertTrue(
            ObjectE::get()->dataQuery()->groupby('"SortOrder"')->exists(),
            'Existence of query for ObjectE is not affected by group by'
        );
        $this->assertTrue(
            ObjectE::get()->limit(1)->exists(),
            'Existence of query for ObjectE is not affected by limit if records are returned'
        );
        $this->assertFalse(
            ObjectE::get()->limit(4, 9999)->exists(),
            'Existence of query for ObjectE is affected by limit if no records are returned'
        );

        $query = new DataQuery(ObjectE::class);
        $this->assertTrue(
            $query->exists(),
            'exist returns true if query return results'
        );
        $query = new DataQuery(ObjectE::class);
        $this->assertFalse(
            $query->where(['"Title" = ?' => 'Foo'])->exists(),
            'exist returns false if there\'s no results'
        );
        $query = new DataQuery(ObjectE::class);
        $this->assertTrue(
            $query->groupby('"SortOrder"')->exists(),
            'exist is unaffected by group by'
        );
        $query = new DataQuery(ObjectE::class);
        $this->assertTrue(
            $query->limit(1)->exists(),
            'exist is unaffected by limit as long as one recard is returned'
        );
        $this->assertFalse(
            $query->limit(1, 9999)->exists(),
            'exist is false when a limit returns no results'
        );
    }

    public static function provideWith()
    {
        return [
            // Simple scenarios to test auto-join functionality
            'naive CTE query with array join' => [
                'dataClass' => DataQueryTest\DateAndPriceObject::class,
                'name' => 'cte',
                'query' => new SQLSelect(
                    ['"DataQueryTest_DateAndPriceObject"."ID"'],
                    '"DataQueryTest_DateAndPriceObject"',
                    ['"DataQueryTest_DateAndPriceObject"."Price" > 200']
                ),
                'cteFields' => ['cte_id'],
                'recursive' => false,
                'extraManipulations' => [
                    'innerJoin' => ['cte', '"DataQueryTest_DateAndPriceObject"."ID" = "cte"."cte_id"'],
                ],
                'expectedItems' => [
                    'fixtures' => [
                        'obj4',
                        'obj5',
                    ],
                ],
            ],
            'naive CTE query with string join' => [
                'dataClass' => DataQueryTest\DateAndPriceObject::class,
                'name' => 'cte',
                'query' => new SQLSelect('200'),
                'cteFields' => ['value'],
                'recursive' => false,
                'extraManipulations' => [
                    'innerJoin' => ['cte', '"DataQueryTest_DateAndPriceObject"."Price" < "cte"."value"'],
                ],
                'expectedItems' => [
                    'fixtures' => [
                        'nullobj',
                        'obj1',
                        'obj2',
                    ]
                ],
            ],
            // Simple scenario to test where the query is another DataQuery
            'naive CTE query with DataQuery' => [
                'dataClass' => DataQueryTest\DateAndPriceObject::class,
                'name' => 'cte',
                'query' => DataQueryTest\ObjectF::class,
                'cteFields' => ['MyDate'],
                'recursive' => false,
                'extraManipulations' => [
                    'innerJoin' => ['cte', '"DataQueryTest_DateAndPriceObject"."Date" = "cte"."MyDate"'],
                ],
                'expectedItems' => [
                    'fixtures' => [
                        'obj1',
                        'obj2',
                    ]
                ],
            ],
            // Extrapolate missing data with a recursive query
            // Missing data will be returned as records with no ID
            'recursive CTE with extrapolated data' => [
                'dataClass' => DataQueryTest\DateAndPriceObject::class,
                'name' => 'dates',
                'query' => (new SQLSelect(
                    'MIN("DataQueryTest_DateAndPriceObject"."Date")',
                    "DataQueryTest_DateAndPriceObject",
                    '"DataQueryTest_DateAndPriceObject"."Date" IS NOT NULL'
                ))->addUnion(
                    new SQLSelect(
                        'Date + INTERVAL 1 DAY',
                        'dates',
                        ['Date + INTERVAL 1 DAY <= (SELECT MAX("DataQueryTest_DateAndPriceObject"."Date") FROM "DataQueryTest_DateAndPriceObject")']
                    ),
                    SQLSelect::UNION_ALL
                ),
                'cteFields' => ['Date'],
                'recursive' => true,
                'extraManipulations' => [
                    'selectField' => ['COALESCE("DataQueryTest_DateAndPriceObject"."Date", "dates"."Date")', 'Date'],
                    'setAllowCollidingFieldStatements' => [true],
                    'sort' => ['dates.Date'],
                    'rightJoin' => ['dates', '"DataQueryTest_DateAndPriceObject"."Date" = "dates"."Date"'],
                ],
                'expectedItems' => [
                    'data' => [
                        ['fixtureName' => 'obj5'],
                        ['fixtureName' => 'obj4'],
                        ['Date' => '2023-01-06'],
                        ['Date' => '2023-01-05'],
                        ['fixtureName' => 'obj3'],
                        ['Date' => '2023-01-03'],
                        ['fixtureName' => 'obj2'],
                        ['fixtureName' => 'obj1'],
                    ]
                ],
            ],
            // Get the ancestors of a given record with a recursive query
            'complex hierarchical CTE with explicit columns' => [
                'dataClass' => SQLSelectTest\CteRecursiveObject::class,
                'name' => 'hierarchy',
                'query' => (
                    new SQLSelect(
                        '"SQLSelectTestCteRecursive"."ParentID"',
                        "SQLSelectTestCteRecursive",
                        [['"SQLSelectTestCteRecursive"."ParentID" > 0 AND "SQLSelectTestCteRecursive"."Title" = ?' => 'child of child1']]
                    )
                )->addUnion(new SQLSelect(
                    '"SQLSelectTestCteRecursive"."ParentID"',
                    ['"hierarchy"', '"SQLSelectTestCteRecursive"'],
                    ['"SQLSelectTestCteRecursive"."ParentID" > 0 AND "SQLSelectTestCteRecursive"."ID" = "hierarchy"."parent_id"']
                )),
                'cteFields' => ['parent_id'],
                'recursive' => true,
                'extraManipulations' => [
                    'innerJoin' => ['hierarchy', '"SQLSelectTestCteRecursive"."ID" = "hierarchy"."parent_id"'],
                ],
                'expectedItems' => [
                    'fixtures' => [
                        'grandparent',
                        'parent',
                        'child1',
                    ],
                ],
            ],
        ];
    }

    #[DataProvider('provideWith')]
    public function testWith(
        string $dataClass,
        string $name,
        string|SQLSelect $query,
        array $cteFields,
        bool $recursive,
        array $extraManipulations,
        array $expectedItems
    ) {
        if (!DB::get_conn()->supportsCteQueries()) {
            $this->markTestSkipped('The current database does not support WITH clauses');
        }
        if ($recursive && !DB::get_conn()->supportsCteQueries(true)) {
            $this->markTestSkipped('The current database does not support recursive WITH clauses');
        }

        // We can't instantiate a DataQuery in a provider method because it requires the injector, which isn't
        // initialised that early. So we just pass the dataclass instead and instiate the query here.
        if (is_string($query)) {
            $query = new DataQuery($query);
        }

        $dataQuery = new DataQuery($dataClass);
        $dataQuery->with($name, $query, $cteFields, $recursive);

        foreach ($extraManipulations as $method => $args) {
            $dataQuery->$method(...$args);
        }

        $expected = [];

        if (isset($expectedItems['fixtures'])) {
            foreach ($expectedItems['fixtures'] as $fixtureName) {
                $expected[] = $this->idFromFixture($dataClass, $fixtureName);
            }
            $this->assertEquals($expected, $dataQuery->execute()->column('ID'));
        }

        if (isset($expectedItems['data'])) {
            foreach ($expectedItems['data'] as $data) {
                if (isset($data['fixtureName'])) {
                    $data = $this->objFromFixture($dataClass, $data['fixtureName'])->toMap();
                } else {
                    $data['ClassName'] = null;
                    $data['LastEdited'] = null;
                    $data['Created'] = null;
                    $data['Price'] = null;
                    $data['ID'] = null;
                }
                $expected[] = $data;
            }
            $this->assertListEquals($expected, new ArrayList(iterator_to_array($dataQuery->execute(), true)));
        }
    }

    /**
     * tests the WITH clause, using a DataQuery as the CTE query
     */
    public function testWithUsingDataQuery()
    {
        if (!DB::get_conn()->supportsCteQueries(true)) {
            $this->markTestSkipped('The current database does not support recursive WITH clauses');
        }
        $dataQuery = new DataQuery(SQLSelectTest\CteRecursiveObject::class);
        $cteQuery = new DataQuery(SQLSelectTest\CteRecursiveObject::class);
        $cteQuery->where([
            '"SQLSelectTestCteRecursive"."ParentID" > 0',
            '"SQLSelectTestCteRecursive"."Title" = ?' => 'child of child2'
        ]);
        $cteQuery->union(new SQLSelect(
            '"SQLSelectTestCteRecursive"."ParentID"',
            ['"hierarchy"', '"SQLSelectTestCteRecursive"'],
            [
                '"SQLSelectTestCteRecursive"."ParentID" > 0',
                '"SQLSelectTestCteRecursive"."ID" = "hierarchy"."ParentID"'
            ]
        ));
        $dataQuery->with('hierarchy', $cteQuery, ['ParentID'], true);
        $dataQuery->innerJoin('hierarchy', '"SQLSelectTestCteRecursive"."ID" = "hierarchy"."ParentID"');

        $expectedFixtures = [
            'child2',
            'parent',
            'grandparent',
        ];
        $expectedData = [];
        foreach ($expectedFixtures as $fixtureName) {
            $expectedData[] = $this->objFromFixture(SQLSelectTest\CteRecursiveObject::class, $fixtureName)->toMap();
        }
        $this->assertListEquals($expectedData, new ArrayList(iterator_to_array($dataQuery->execute(), true)));
    }

    /**
     * tests the WITH clause, using a DataQuery as the CTE query and as the unioned recursive query
     */
    public function testWithUsingOnlyDataQueries()
    {
        if (!DB::get_conn()->supportsCteQueries(true)) {
            $this->markTestSkipped('The current database does not support recursive WITH clauses');
        }
        $dataQuery = new DataQuery(SQLSelectTest\CteRecursiveObject::class);
        $cteQuery = new DataQuery(SQLSelectTest\CteRecursiveObject::class);
        $cteQuery->where([
            '"SQLSelectTestCteRecursive"."ParentID" > 0',
            '"SQLSelectTestCteRecursive"."Title" = ?' => 'child of child2'
        ]);
        $cteQuery->union((new DataQuery(SQLSelectTest\CteRecursiveObject::class))
            ->innerJoin('hierarchy', '"SQLSelectTestCteRecursive"."ID" = "hierarchy"."ParentID"')
            ->where('"SQLSelectTestCteRecursive"."ParentID" > 0')
            ->sort(null)
            ->distinct(false));
        // This test exists because previously when $cteFields was empty, it would cause an error with the above setup.
        $dataQuery->with('hierarchy', $cteQuery, [], true);
        $dataQuery->innerJoin('hierarchy', '"SQLSelectTestCteRecursive"."ID" = "hierarchy"."ParentID"');

        $expectedFixtures = [
            'child2',
            'parent',
            'grandparent',
        ];
        $expectedData = [];
        foreach ($expectedFixtures as $fixtureName) {
            $expectedData[] = $this->objFromFixture(SQLSelectTest\CteRecursiveObject::class, $fixtureName)->toMap();
        }
        $this->assertListEquals($expectedData, new ArrayList(iterator_to_array($dataQuery->execute(), true)));
    }

    /**
     * Tests that CTE queries have appropriate JOINs for subclass tables etc.
     * If `$query->query()->` was replaced with `$query->query->` in DataQuery::with(), this test would throw an exception.
     */
    #[DoesNotPerformAssertions]
    public function testWithUsingDataQueryAppliesRelations()
    {
        if (!DB::get_conn()->supportsCteQueries()) {
            $this->markTestSkipped('The current database does not support WITH clauses');
        }
        $dataQuery = new DataQuery(DataQueryTest\ObjectG::class);
        $cteQuery = new DataQuery(DataQueryTest\ObjectG::class);
        $cteQuery->where(['"DataQueryTest_G"."SubClassOnlyField" = ?' => 'This is the one']);
        $dataQuery->with('test_implicit_joins', $cteQuery, ['ID']);
        $dataQuery->innerJoin('test_implicit_joins', '"DataQueryTest_G"."ID" = "test_implicit_joins"."ID"');
        // This will throw an exception if it fails - it passes if there's no exception.
        $dataQuery->execute();
    }

    public function testDistinctCount()
    {
        // This should return 1, not 2. We have two records in the "TestKs" relation called 'sam' but only one 'Distinct' ObjectJ parent record
        $count = DataQueryTest\ObjectJ::get()->filter("TestKs.Name", 'sam')->count();
        $this->assertEquals(1, $count);

        // We have two 'sam' objects
        $count = DataQueryTest\ObjectK::get()->filter('Name', 'sam')->count();
        $this->assertEquals(2, $count);

        $distinct = $this->objFromFixture(DataQueryTest\ObjectJ::class, 'distinct1');
        $count = $distinct->TestKs()->count();
        $this->assertEquals(2, $count);
    }
}
