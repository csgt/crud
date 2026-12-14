<?php
namespace Csgt\Crud\Tests;

use Csgt\Crud\Tests\Fixtures\Client;
use Csgt\Crud\Tests\Fixtures\ClientsController;
use Csgt\Crud\Tests\Fixtures\SetupClientsController;
use Illuminate\Http\Request;

/**
 * One group of tests per method of CrudController that shapes the listing
 * query. Everything is asserted on the generated SQL and bindings.
 */
class CrudControllerTest extends TestCase
{
    protected $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new ClientsController;
    }

    protected function query()
    {
        return Client::query();
    }

    /*==================== getSelect ====================*/

    public function testGetSelectReturnsOneExpressionPerLocalShownField()
    {
        $columns = $this->call($this->controller, 'getLocalShowFields');
        $select  = $this->call($this->controller, 'getSelect', [$columns]);

        $this->assertCount(count($columns), $select);
        $this->assertSame(
            ['name', 'CONCAT(name, id) AS composed'],
            array_map(function ($expression) {
                return $expression->getValue(\Illuminate\Database\Capsule\Manager::connection()->getQueryGrammar());
            }, $select)
        );
    }

    /*==================== getLocalShowFields ====================*/

    public function testGetLocalShowFieldsExcludesRelationsMultiAndHiddenFields()
    {
        $fields = array_column($this->call($this->controller, 'getLocalShowFields'), 'field');

        $this->assertSame(['name', 'CONCAT(name, id) AS composed'], $fields);
    }

    /*==================== getForeignShowFields ====================*/

    public function testGetForeignShowFieldsGroupsColumnsByRelation()
    {
        $foreigns = $this->call($this->controller, 'getForeignShowFields');

        $this->assertSame(['country'], array_keys($foreigns));
        $this->assertSame('name AS country_name', trim($foreigns['country'][0][0]));
    }

    /*==================== getShowMultipleFields ====================*/

    public function testGetShowMultipleFieldsReturnsOnlyMultiFields()
    {
        $multi = array_column($this->call($this->controller, 'getShowMultipleFields'), 'field');

        $this->assertSame(['tags'], $multi);
    }

    /*==================== getFieldOrder ====================*/

    public function testGetFieldOrderKeepsColumnOrderAndAppendsTheUniqueId()
    {
        $order = $this->call($this->controller, 'getFieldOrder');

        $this->assertSame(
            ['name', 'country.name AS country_name', 'tags', 'CONCAT(name, id) AS composed', '___id___'],
            $order
        );
    }

    /*==================== getFilterColumns ====================*/

    public function testGetFilterColumnsExposesIndexPlainLabelAndType()
    {
        $this->controller->setField([
            'field' => 'created_at',
            'name' => 'Created at',
            'type' => 'date',
        ]);
        $columns = $this->call($this->controller, 'getFilterColumns');

        $this->assertSame([0, 1, 2, 3, 4], array_column($columns, 'index'));
        $this->assertSame(['Name', 'Country', 'Tags', 'Composed', 'Created at'], array_column($columns, 'label'));
        $this->assertSame(['string', 'string', 'multi', 'string', 'date'], array_column($columns, 'type'));
    }

    /*==================== stripAlias ====================*/

    public function testStripAliasRemovesTheAliasAndKeepsPlainColumns()
    {
        $this->assertSame('country.name', $this->call($this->controller, 'stripAlias', ['country.name AS country_name']));
        $this->assertSame('name', $this->call($this->controller, 'stripAlias', ['  name  ']));
        $this->assertSame('CONCAT(a, b)', $this->call($this->controller, 'stripAlias', ['CONCAT(a, b) as composed']));
    }

    /*==================== qualifyRelatedColumn ====================*/

    public function testQualifyRelatedColumnOnlyPrefixesPlainIdentifiers()
    {
        $model = new \Csgt\Crud\Tests\Fixtures\Country;

        $this->assertSame('countries.name', $this->call($this->controller, 'qualifyRelatedColumn', [$model, 'name']));
        $this->assertSame('CONCAT(a, b)', $this->call($this->controller, 'qualifyRelatedColumn', [$model, 'CONCAT(a, b)']));
        $this->assertSame('other.name', $this->call($this->controller, 'qualifyRelatedColumn', [$model, 'other.name']));
    }

    /*==================== applyOrderToQuery ====================*/

    public function testApplyOrderToQueryOrdersALocalColumn()
    {
        $query = $this->query();
        $this->call($this->controller, 'applyOrderToQuery', [$query, 'name', 'desc']);

        $this->assertStringContainsString('order by "name" desc', $query->toSql());
    }

    public function testApplyOrderToQueryOrdersARawExpressionWithoutQuotingIt()
    {
        $query = $this->query();
        $this->call($this->controller, 'applyOrderToQuery', [$query, 'CONCAT(name, id) AS composed', 'asc']);

        $this->assertStringContainsString('order by CONCAT(name, id) asc', $query->toSql());
    }

    public function testApplyOrderToQueryOrdersARelationWithACorrelatedSubquery()
    {
        $query = $this->query();
        $this->call($this->controller, 'applyOrderToQuery', [$query, 'country.name AS country_name', 'desc']);

        $sql = $query->toSql();

        $this->assertStringContainsString('order by (select countries.name from "countries"', $sql);
        $this->assertStringContainsString('"clients"."country_id" = "countries"."id"', $sql);
        $this->assertStringContainsString('limit 1) desc', $sql);
        $this->assertStringNotContainsString('country_name', $sql);
    }

    public function testApplyOrderToQueryFallsBackToAPlainOrderForAnUnknownRelation()
    {
        $query = $this->query();
        $this->call($this->controller, 'applyOrderToQuery', [$query, 'missing.name', 'asc']);

        $this->assertStringContainsString('order by "missing"."name" asc', $query->toSql());
    }

    /*==================== applyColumnFilter ====================*/

    public function testApplyColumnFilterMatchesALocalColumn()
    {
        $columns = $this->call($this->controller, 'getShowFields');
        $query   = $this->query();

        $this->call($this->controller, 'applyColumnFilter', [$query, $columns[0], '%acme%']);

        $this->assertStringContainsString('where "name" like ?', $query->toSql());
        $this->assertSame(['%acme%'], $query->getBindings());
    }

    public function testApplyColumnFilterMatchesARelationColumnThroughWhereHas()
    {
        $columns = $this->call($this->controller, 'getShowFields');
        $query   = $this->query();

        $this->call($this->controller, 'applyColumnFilter', [$query, $columns[1], '%mex%']);

        $sql = $query->toSql();

        $this->assertStringContainsString('exists (select * from "countries"', $sql);
        $this->assertStringContainsString('"name" like ?', $sql);
        $this->assertStringNotContainsString('country_name', $sql);
        $this->assertSame(['%mex%'], $query->getBindings());
    }

    public function testApplyColumnFilterMatchesAMultiFieldThroughItsRelation()
    {
        $columns = $this->call($this->controller, 'getShowFields');
        $query   = $this->query();

        $this->call($this->controller, 'applyColumnFilter', [$query, $columns[2], '%vip%']);

        $sql = $query->toSql();

        $this->assertStringContainsString('exists (select * from "tags"', $sql);
        $this->assertStringContainsString('"client_tag"', $sql);
        $this->assertSame(['%vip%'], $query->getBindings());
    }

    public function testApplyColumnFilterUsesWhereRawForExpressions()
    {
        $columns = $this->call($this->controller, 'getShowFields');
        $query   = $this->query();

        $this->call($this->controller, 'applyColumnFilter', [$query, $columns[3], '%abc%']);

        $this->assertStringContainsString('CONCAT(name, id) LIKE ?', $query->toSql());
        $this->assertStringNotContainsString('composed', $query->toSql());
        $this->assertSame(['%abc%'], $query->getBindings());
    }

    /*==================== applyFiltersToQuery ====================*/

    public function testApplyFiltersToQueryAppliesEveryValidFilter()
    {
        $query = $this->query();

        $applied = $this->call($this->controller, 'applyFiltersToQuery', [$query, [
            ['column' => 0, 'value' => 'acme'],
            ['column' => 1, 'value' => 'mex'],
        ]]);

        $this->assertTrue($applied);
        $this->assertSame(['%acme%', '%mex%'], $query->getBindings());
    }

    public function testApplyFiltersToQueryIgnoresEmptyUnknownAndMalformedFilters()
    {
        $query = $this->query();

        $applied = $this->call($this->controller, 'applyFiltersToQuery', [$query, [
            ['column' => 0, 'value' => '   '],
            ['column' => 99, 'value' => 'x'],
            ['column' => 'not-an-index', 'value' => 'x'],
            ['value' => 'no column'],
            'not an array',
        ]]);

        $this->assertFalse($applied);
        $this->assertSame([], $query->getBindings());
        $this->assertStringNotContainsString('where', $query->toSql());
    }

    public function testApplyFiltersToQueryIgnoresANonArrayPayload()
    {
        $query = $this->query();

        $this->assertFalse($this->call($this->controller, 'applyFiltersToQuery', [$query, 'nope']));
        $this->assertSame([], $query->getBindings());
    }

    /*==================== downLevel ====================*/

    public function testDownLevelRemovesTheLastSegmentOfThePath()
    {
        $this->assertSame('clients', $this->call($this->controller, 'downLevel', ['clients/5']));
        $this->assertSame('', $this->call($this->controller, 'downLevel', ['clients']));
    }

    /*==================== setters ====================*/

    public function testSetFieldAcceptsTheTimeType()
    {
        // index.blade.php renders "time" alongside "date" and "datetime", so
        // setField() has to accept it or the column can never be declared.
        $fields = $this->read($this->controller, 'fields');
        $time = array_values(array_filter($fields, function ($field) {
            return $field['field'] === 'opens_at';
        }));

        $this->assertCount(1, $time);
        $this->assertSame('time', $time[0]['type']);
    }

    public function testSetFieldRejectsUnknownKeys()
    {
        $this->assertSame('Clients', $this->controller->getTitle());
        $this->assertCount(6, $this->read($this->controller, 'fields'));
    }

    /*==================== callAction ====================*/

    public function testStateDoesNotPileUpWhenTheInstanceIsReusedAcrossRequests()
    {
        $controller = new SetupClientsController;
        $request    = new Request;

        $controller->callAction('action', [$request]);
        $expected = [
            'fields'       => count($this->read($controller, 'fields')),
            'extraButtons' => count($this->read($controller, 'extraButtons')),
            'wheres'       => count($this->read($controller, 'wheres')),
            'queryScopes'  => count($this->read($controller, 'queryScopes')),
        ];
        $this->assertSame(['fields' => 2, 'extraButtons' => 1, 'wheres' => 1, 'queryScopes' => 1], $expected);

        for ($i = 0; $i < 3; $i++) {
            $controller->callAction('action', [$request]);
        }

        $this->assertCount($expected['fields'], $this->read($controller, 'fields'));
        $this->assertCount($expected['extraButtons'], $this->read($controller, 'extraButtons'));
        $this->assertCount($expected['wheres'], $this->read($controller, 'wheres'));
        $this->assertCount($expected['queryScopes'], $this->read($controller, 'queryScopes'));
    }

    public function testStateSetInTheConstructorSurvivesTheRestore()
    {
        $before = count($this->read($this->controller, 'fields'));

        $this->controller->callAction('getTitle', []);
        $this->controller->callAction('getTitle', []);

        $this->assertCount($before, $this->read($this->controller, 'fields'));
        $this->assertSame('Clients', $this->controller->getTitle());
    }

    /*==================== setQueryScope / setRowOptions ====================*/

    public function testQueryScopesReceiveTheQueryAndKeepTheirBindings()
    {
        $this->controller->setQueryScope(function ($query) {
            $query->whereRaw('owner_id = ?', [7]);
        });
        $this->controller->setQueryScope(function ($query) {
            $query->whereIn('country_id', [1, 2]);
        });

        $query = $this->query();
        foreach ($this->read($this->controller, 'queryScopes') as $scope) {
            call_user_func($scope, $query);
        }

        $this->assertStringContainsString('owner_id = ?', $query->toSql());
        $this->assertStringContainsString('"country_id" in (?, ?)', $query->toSql());
        $this->assertSame([7, 1, 2], $query->getBindings());
    }

    public function testRowOptionsAreOffUnlessACallbackIsSet()
    {
        $this->assertNull($this->read($this->controller, 'rowOptions'));

        $this->controller->setRowOptions(function ($item) {
            return ['update' => false, 'view' => true];
        });

        $callback = $this->read($this->controller, 'rowOptions');
        $this->assertSame(['update' => false, 'view' => true], $callback(new Client));
    }
}
