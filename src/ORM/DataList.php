<?php

namespace SilverStripe\ORM;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\Debug;
use SilverStripe\ORM\Queries\SQLConditionGroup;
use SilverStripe\Model\ModelData;
use Exception;
use InvalidArgumentException;
use LogicException;
use BadMethodCallException;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Resettable;
use SilverStripe\Dev\Deprecation;
use SilverStripe\ORM\Connect\Query;
use Traversable;
use SilverStripe\ORM\DataQuery;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\List\Map;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\Filters\SearchFilterable;

/**
 * Implements a "lazy loading" DataObjectSet.
 * Uses {@link DataQuery} to do the actual query generation.
 *
 * DataLists are _immutable_ as far as the query they represent is concerned. When you call a method that
 * alters the query, a new DataList instance is returned, rather than modifying the existing instance
 *
 * When you add or remove an element to the list the query remains the same, but because you have modified
 * the underlying data the contents of the list changes. These are some of those methods:
 *
 *   - add
 *   - addMany
 *   - remove
 *   - removeMany
 *   - removeByID
 *   - removeByFilter
 *   - removeAll
 *
 * Subclasses of DataList may add other methods that have the same effect.
 *
 * @template T of DataObject
 * @implements SS_List<T>
 */
class DataList extends ModelData implements SS_List, Resettable
{
    use SearchFilterable;

    /**
     * Whether to use placeholders for integer IDs on Primary and Foreign keys during a WHERE IN query
     * It is significantly faster to not use placeholders
     */
    private static bool $use_placeholders_for_integer_ids = false;

    /**
     * The DataObject class name that this data list is querying
     *
     * @var class-string<T>
     */
    protected $dataClass;

    /**
     * The {@link DataQuery} object responsible for getting this DataList's records
     *
     * @var DataQuery
     */
    protected $dataQuery;

    /**
     * A cached Query to save repeated database calls. {@see DataList::getTemplateIteratorCount()}
     *
     * @var Query
     */
    protected $finalisedQuery;

    /**
     * A de-duped list of all relation chains to eagerly fetch data for
     */
    private array $eagerLoadRelationChains = [];

    /**
     * A full list of all relations (including partial and complete relation chains)
     * that we will eagerly fetch data for
     *
     * Used to avoid fetching duplicate relations
     */
    private array $eagerLoadAllRelations = [];

    /**
     * Eagerly loaded relational data
     */
    private array $eagerLoadedData = [];

    /**
     * Whether the query result should be cached or not
     */
    private bool $useCache = false;

    /**
     * @internal
     */
    private static array $cachedQueries = [];

    public static function reset(string $class = ''): void
    {
        if ($class) {
            // Reset for all superclasses as well, since superclass queries
            // include records from subclasses
            $classHierarchy = ClassInfo::ancestry($class);
            foreach ($classHierarchy as $currentClass) {
                unset(DataList::$cachedQueries[$currentClass]);
            }
        } else {
            DataList::$cachedQueries = [];
        }
        // DataQuery::reset will go through the ancestry too
        DataQuery::reset($class);
    }

    /**
     * Reset the query cache and destroy associated objects.
     */
    public static function resetAndDestroyCache(): void
    {
        foreach (DataList::$cachedQueries as $cache) {
            foreach ($cache as $data) {
                foreach ($data['records'] as $record) {
                    $record->destroy();
                }
            }
        }
        static::reset();
    }

    /**
     * Create a new DataList.
     * No querying is done on construction, but the initial query schema is set up.
     *
     * @param class-string<T> $dataClass - The DataObject class to query.
     */
    public function __construct($dataClass)
    {
        $this->dataClass = $dataClass;
        $this->dataQuery = new DataQuery($this->dataClass);

        parent::__construct();
    }

    /**
     * Get the dataClass name for this DataList, ie the DataObject ClassName
     *
     * @return class-string<T>
     */
    public function dataClass()
    {
        return $this->dataClass;
    }

    /**
     * When cloning this object, clone the dataQuery object as well
     */
    public function __clone()
    {
        $this->dataQuery = clone $this->dataQuery;
        $this->finalisedQuery = null;
        $this->eagerLoadedData = [];
    }

    /**
     * Return a copy of the internal {@link DataQuery} object
     *
     * Because the returned value is a copy, modifying it won't affect this list's contents. If
     * you want to alter the data query directly, use the alterDataQuery method
     *
     * @return DataQuery
     */
    public function dataQuery()
    {
        return clone $this->dataQuery;
    }

    /**
     * @var bool - Indicates if we are in an alterDataQueryCall already, so alterDataQuery can be re-entrant
     */
    protected $inAlterDataQueryCall = false;

    /**
     * Return a new DataList instance with the underlying {@link DataQuery} object altered
     *
     * If you want to alter the underlying dataQuery for this list, this wrapper method
     * will ensure that you can do so without mutating the existing List object.
     *
     * It clones this list, calls the passed callback function with the dataQuery of the new
     * list as it's first parameter (and the list as it's second), then returns the list
     *
     * Note that this function is re-entrant - it's safe to call this inside a callback passed to
     * alterDataQuery
     *
     * @param callable $callback
     * @return static<T>
     * @throws Exception
     */
    public function alterDataQuery($callback)
    {
        if ($this->inAlterDataQueryCall) {
            $list = $this;

            $res = call_user_func($callback, $list->dataQuery, $list);
            if ($res) {
                $list->dataQuery = $res;
                $list->dataQuery->setUseCache($list->useCache);
            }

            return $list;
        }

        $list = clone $this;
        $list->inAlterDataQueryCall = true;

        try {
            $res = $callback($list->dataQuery, $list);
            if ($res) {
                $list->dataQuery = $res;
                $list->dataQuery->setUseCache($list->useCache);
            }
        } catch (Exception $e) {
            $list->inAlterDataQueryCall = false;
            throw $e;
        }

        $list->inAlterDataQueryCall = false;
        return $list;
    }

    /**
     * Return a new DataList instance with the underlying {@link DataQuery} object changed
     *
     * @param DataQuery $dataQuery
     * @return static<T>
     */
    public function setDataQuery(DataQuery $dataQuery)
    {
        $clone = clone $this;
        $clone->dataQuery = $dataQuery;
        $clone->dataClass = $dataQuery->dataClass();
        $dataQuery->setUseCache($clone->useCache);
        return $clone;
    }

    /**
     * Returns a new DataList instance with the specified query parameter assigned
     *
     * @param string|array $keyOrArray Either the single key to set, or an array of key value pairs to set
     * @param mixed $val If $keyOrArray is not an array, this is the value to set
     * @return static<T>
     */
    public function setDataQueryParam($keyOrArray, $val = null)
    {
        $clone = clone $this;

        if (is_array($keyOrArray)) {
            foreach ($keyOrArray as $key => $value) {
                $clone->dataQuery->setQueryParam($key, $value);
            }
        } else {
            $clone->dataQuery->setQueryParam($keyOrArray, $val);
        }

        return $clone;
    }

    /**
     * Returns the SQL query that will be used to get this DataList's records.  Good for debugging. :-)
     *
     * @param array $parameters Out variable for parameters required for this query
     * @return string The resulting SQL query (may be parameterised)
     */
    public function sql(&$parameters = [])
    {
        return $this->dataQuery->sql($parameters);
    }

    /**
     * Set whether to cache the result of this query or not.
     * Query uniqueness is based on the query itself (tables, joins, sort, filter, etc) and eagerloading relations.
     * That means a query with eagerloaded relations won't match an otherwise identical query with no eagerloading,
     * though that implementation detail is subject to change.
     *
     * @return static<T>
     */
    public function setUseCache(bool $useCache): static
    {
        $this->useCache = $useCache;
        $this->dataQuery->setUseCache($useCache);
        return $this;
    }

    /**
     * Return a new DataList instance with a WHERE clause added to this list's query.
     *
     * This method accepts raw SQL so could be vulnerable to SQL injection attacks if used incorrectly,
     * it's preferable to use filter() instead which does not allow raw SQL.
     *
     * Supports parameterised queries.
     * See SQLSelect::addWhere() for syntax examples, although DataList
     * won't expand multiple method arguments as SQLSelect does.
     *
     *
     * @param string|array|SQLConditionGroup $filter Predicate(s) to set, as escaped SQL statements or
     * parameterised queries
     * @return static<T>
     */
    public function where($filter)
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($filter) {
            $query->where($filter);
        });
    }

    /**
     * Return a new DataList instance with a WHERE clause added to this list's query.
     * All conditions provided in the filter will be joined with an OR
     *
     * This method accepts raw SQL so could be vulnerable to SQL injection attacks if used incorrectly,
     * it's preferable to use filterAny() instead which does not allow raw SQL
     *
     * Supports parameterised queries.
     * See SQLSelect::addWhere() for syntax examples, although DataList
     * won't expand multiple method arguments as SQLSelect does.
     *
     * @param string|array|SQLConditionGroup $filter Predicate(s) to set, as escaped SQL statements or
     * parameterised queries
     * @return static<T>
     */
    public function whereAny($filter)
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($filter) {
            $query->whereAny($filter);
        });
    }

    /**
     * Returns true if this DataList can be sorted by the given field.
     */
    public function canSortBy(string $fieldName): bool
    {
        return $this->dataQuery()->query()->canSortBy($fieldName);
    }

    /**
     * Returns true if this DataList can be filtered by the given field.
     *
     * @param string $fieldName (May be a related field in dot notation like Member.FirstName)
     */
    public function canFilterBy(string $fieldName): bool
    {
        $model = singleton($this->dataClass);
        $relations = explode(".", $fieldName ?? '');
        // First validate the relationships
        $fieldName = array_pop($relations);
        foreach ($relations as $r) {
            $relationClass = $model->getRelationClass($r);
            if (!$relationClass) {
                return false;
            }
            $model = singleton($relationClass);
            if (!$model) {
                return false;
            }
        }
        // Then check field
        if ($model->hasDatabaseField($fieldName)) {
            return true;
        }
        return false;
    }

    /**
     * Return a new DataList instance with the records returned in this query
     * restricted by a limit clause.
     * @return static<T>
     */
    public function limit(?int $length, int $offset = 0): static
    {
        if ($length !== null && $length < 0) {
            throw new InvalidArgumentException("\$length can not be negative. $length was provided.");
        }

        if ($offset < 0) {
            throw new InvalidArgumentException("\$offset can not be negative. $offset was provided.");
        }

        return $this->alterDataQuery(function (DataQuery $query) use ($length, $offset) {
            $query->limit($length, $offset);
        });
    }

    /**
     * Return a new DataList instance with distinct records or not
     *
     * @param bool $value
     * @return static<T>
     */
    public function distinct($value)
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($value) {
            $query->distinct($value);
        });
    }

    /**
     * Return a new DataList instance as a copy of this data list with the sort order set
     *
     * Raw SQL is not accepted, only actual field names can be passed
     *
     * @param string|array|null $args
     * @example $list = $list->sort('Name'); // default ASC sorting
     * @example $list = $list->sort('"Name"'); // field names can have double quotes around them
     * @example $list = $list->sort('Name ASC, Age DESC');
     * @example $list = $list->sort('Name', 'ASC');
     * @example $list = $list->sort(['Name' => 'ASC', 'Age' => 'DESC']);
     * @example $list = $list->sort('MyRelation.MyColumn ASC')
     * @example $list->sort(null); // wipe any existing sort
     *
     * @return static<T>
     */
    public function sort(...$args): static
    {
        $count = count($args);
        if ($count == 0) {
            return $this;
        }
        if ($count > 2) {
            throw new InvalidArgumentException('This method takes zero, one or two arguments');
        }
        if ($count == 2) {
            list($column, $direction) = $args;
            $sort = [$column => $direction];
        } else {
            $sort = $args[0];
            if (!is_string($sort) && !is_array($sort) && !is_null($sort)) {
                throw new InvalidArgumentException('sort() arguments must either be a string, an array, or null');
            }
            if (is_null($sort)) {
                // Set an an empty array here to cause any existing sort on the DataLists to be wiped
                // later on in this method
                $sort = [];
            } elseif (empty($sort)) {
                throw new InvalidArgumentException('Invalid sort parameter');
            }
            // If $sort is string then convert string to array to allow for validation
            if (is_string($sort)) {
                $newSort = [];
                // Making the assumption here there are no commas in column names
                // Other parts of silverstripe will break if there are commas in column names
                foreach (explode(',', $sort) as $colDir) {
                    // Using regex instead of explode(' ') in case column name includes spaces
                    if (preg_match('/^(.+) ([^"]+)$/i', trim($colDir), $matches)) {
                        list($column, $direction) = [$matches[1], $matches[2]];
                    } else {
                        list($column, $direction) = [$colDir, 'ASC'];
                    }
                    $newSort[$column] = $direction;
                }
                $sort = $newSort;
            }
        }
        foreach ($sort as $column => $direction) {
            $this->validateSortColumn($column);
            $this->validateSortDirection($direction);
        }
        return $this->alterDataQuery(function (DataQuery $query, DataList $list) use ($sort) {
            // Wipe the sort
            $query->sort(null, null);
            foreach ($sort as $column => $direction) {
                $list->applyRelation($column, $relationColumn, true);
                $query->sort($relationColumn, $direction, false);
            }
        });
    }

    private function validateSortColumn(string $column): void
    {
        $col = trim($column);
        // Strip double quotes from single field names e.g. '"Title"'
        if (preg_match('#^"[^"]+"$#', $col)) {
            $col = str_replace('"', '', $col);
        }
        // $columnName is a param that is passed by reference so is essentially as a return type
        // it will be returned in quoted SQL "TableName"."ColumnName" notation
        // if it's equal to $col however it means that it WAS originally raw sql, which is disallowed for sort()
        //
        // applyRelation() will also throw an InvalidArgumentException if $column is not raw sql but
        // the Relation.FieldName is not a valid model relationship
        $this->applyRelation($col, $columnName, true);
        if ($col === $columnName) {
            throw new InvalidArgumentException("Invalid sort column $column");
        }
    }

    private function validateSortDirection(string $direction): void
    {
        $dir = strtolower($direction);
        if ($dir !== 'asc' && $dir !== 'desc') {
            throw new InvalidArgumentException("Invalid sort direction $direction");
        }
    }

    /**
     * Set an explicit ORDER BY statement using raw SQL
     *
     * This method accepts raw SQL so could be vulnerable to SQL injection attacks if used incorrectly,
     * it's preferable to use sort() instead which does not allow raw SQL
     * @return static<T>
     */
    public function orderBy(string $orderBy): static
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($orderBy) {
            $query->sort($orderBy, null, true);
        });
    }

    /**
     * Return a copy of this list which only includes items with these characteristics
     *
     * Raw SQL is not accepted, only actual field names can be passed
     *
     * @see SS_List::filter()
     *
     * @example $list = $list->filter('Name', 'bob'); // only bob in the list
     * @example $list = $list->filter('Name', array('aziz', 'bob'); // aziz and bob in list
     * @example $list = $list->filter(array('Name'=>'bob', 'Age'=>21)); // bob with the age 21
     * @example $list = $list->filter(array('Name'=>'bob', 'Age'=>array(21, 43))); // bob with the Age 21 or 43
     * @example $list = $list->filter(array('Name'=>array('aziz','bob'), 'Age'=>array(21, 43)));
     *          // aziz with the age 21 or 43 and bob with the Age 21 or 43
     *
     * Note: When filtering on nullable columns, null checks will be automatically added.
     * E.g. ->filter('Field:not', 'value) will generate '... OR "Field" IS NULL', and
     * ->filter('Field:not', null) will generate '"Field" IS NOT NULL'
     *
     * @param string|array Escaped SQL statement. If passed as array, all keys and values will be escaped internally
     * @return static<T>
     */
    public function filter(...$args): static
    {
        // Validate and process arguments
        switch (sizeof($args ?? [])) {
            case 1:
                $filters = $args[0];

                break;
            case 2:
                $filters = [$args[0] => $args[1]];

                break;
            default:
                throw new InvalidArgumentException('Incorrect number of arguments passed to filter()');
        }

        return $this->addFilter($filters);
    }

    /**
     * Return a new instance of the list with an added filter
     *
     * @param array $filterArray
     * @return static<T>
     */
    public function addFilter($filterArray)
    {
        $list = $this;

        foreach ($filterArray as $expression => $value) {
            $filter = $this->createSearchFilter($expression, $value);
            $list = $list->alterDataQuery([$filter, 'apply']);
        }

        return $list;
    }

    /**
     * Return a copy of this list which contains items matching any of these characteristics.
     *
     * Raw SQL is not accepted, only actual field names can be passed
     *
     * @example // only bob in the list
     *          $list = $list->filterAny('Name', 'bob');
     *          // SQL: WHERE "Name" = 'bob'
     * @example // azis or bob in the list
     *          $list = $list->filterAny('Name', array('aziz', 'bob');
     *          // SQL: WHERE ("Name" IN ('aziz','bob'))
     * @example // bob or anyone aged 21 in the list
     *          $list = $list->filterAny(array('Name'=>'bob, 'Age'=>21));
     *          // SQL: WHERE ("Name" = 'bob' OR "Age" = '21')
     * @example // bob or anyone aged 21 or 43 in the list
     *          $list = $list->filterAny(array('Name'=>'bob, 'Age'=>array(21, 43)));
     *          // SQL: WHERE ("Name" = 'bob' OR ("Age" IN ('21', '43'))
     * @example // all bobs, phils or anyone aged 21 or 43 in the list
     *          $list = $list->filterAny(array('Name'=>array('bob','phil'), 'Age'=>array(21, 43)));
     *          // SQL: WHERE (("Name" IN ('bob', 'phil')) OR ("Age" IN ('21', '43'))
     *
     * @param string|array See {@link filter()}
     * @return static<T>
     */
    public function filterAny(...$args): static
    {
        $numberFuncArgs = count($args);
        $whereArguments = [];

        if ($numberFuncArgs == 1 && is_array($args[0])) {
            $whereArguments = $args[0];
        } elseif ($numberFuncArgs == 2) {
            $whereArguments[$args[0]] = $args[1];
        } else {
            throw new InvalidArgumentException('Incorrect number of arguments passed to filterAny()');
        }

        $list = $this->alterDataQuery(function (DataQuery $query) use ($whereArguments) {
            $subquery = $this->getFilterAnySubquery($query, $whereArguments);
            foreach ($whereArguments as $field => $value) {
                $filter = $this->createSearchFilter($field, $value);
                $filter->apply($subquery);
            }
        });

        return $list;
    }

    private function getFilterAnySubquery(DataQuery $query, array $whereArguments): DataQuery_SubGroup
    {
        $clause = 'WHERE';
        foreach (array_keys($whereArguments) as $field) {
            if (preg_match('#\.(COUNT|SUM|AVG|MIN|MAX)\(#', strtoupper($field))) {
                $clause = 'HAVING';
                break;
            }
        }
        return $query->disjunctiveGroup($clause);
    }

    /**
     * Note that, in the current implementation, the filtered list will be an ArrayList, but this may change in a
     * future implementation.
     *
     * @example $list = $list->filterByCallback(function($item, $list) { return $item->Age == 9; })
     * @return ArrayList<T>
     */
    public function filterByCallback(callable $callback): SS_List
    {
        $output = ArrayList::create();
        foreach ($this as $item) {
            if (call_user_func($callback, $item, $this)) {
                $output->push($item);
            }
        }
        return $output;
    }

    /**
     * Return a copy of this list which only includes items where $fieldToFilterBy matches values in $fieldFromOtherList from $list.
     *
     * If both fields are ID, the $list dataclass must be in the same class hierarchy as the dataclass in this list
     *
     * @param SS_List<DataObject> $list
     * @param string $fieldToFilterBy The name of the field in $this to filter by
     * @param string $fieldFromOtherList The name of the field in $list to get filter values from
     * @return static<T>
     * @throws InvalidArgumentException
     */
    public function filterByList(SS_List $list, string $fieldToFilterBy = 'ID', string $fieldFromOtherList = 'ID'): static
    {
        return $this->filterOrExcludeByList($list, $fieldToFilterBy, $fieldFromOtherList, false);
    }

    /**
     * Given a field or relation name, apply it safely to this datalist.
     *
     * Unlike getRelationName, this is immutable and will fallback to the quoted field
     * name if not a relation.
     *
     * Example use (simple WHERE condition on data sitting in a related table):
     *
     * <code>
     *  $columnName = null;
     *  $list = Page::get()
     *    ->applyRelation('TaxonomyTerms.ID', $columnName)
     *    ->where([$columnName => 'my value']);
     * </code>
     *
     *
     * @param string $field Name of field or relation to apply
     * @param string $columnName Quoted column name (by reference)
     * @param bool $linearOnly Set to true to restrict to linear relations only. Set this
     * if this relation will be used for sorting, and should not include duplicate rows.
     * @return static<T> DataList with this relation applied
     */
    public function applyRelation($field, &$columnName = null, $linearOnly = false)
    {
        // If field is invalid, return it without modification
        if (!$this->isValidRelationName($field)) {
            $columnName = $field;
            return $this;
        }

        // Simple fields without relations are mapped directly
        if (strpos($field ?? '', '.') === false) {
            $columnName = '"' . $field . '"';
            return $this;
        }

        return $this->alterDataQuery(
            function (DataQuery $query) use ($field, &$columnName, $linearOnly) {
                $relations = explode('.', $field ?? '');
                $fieldName = array_pop($relations);

                // Apply relation
                $relationModelName = $query->applyRelation($relations, $linearOnly);
                $relationPrefix = $query->applyRelationPrefix($relations);

                // Find the db field the relation belongs to
                $columnName = DataObject::getSchema()
                    ->sqlColumnForField($relationModelName, $fieldName, $relationPrefix);
            }
        );
    }

    /**
     * Check if the given field specification could be interpreted as an unquoted relation name
     *
     * @param string $field
     * @return bool
     */
    protected function isValidRelationName($field)
    {
        return preg_match('/^[A-Z0-9\._]+$/i', $field ?? '');
    }

    /**
     * Return a copy of this list which does not contain any items that match all params
     *
     * Raw SQL is not accepted, only actual field names can be passed
     *
     * @example $list = $list->exclude('Name', 'bob'); // exclude bob from list
     * @example $list = $list->exclude('Name', array('aziz', 'bob'); // exclude aziz and bob from list
     * @example $list = $list->exclude(array('Name'=>'bob, 'Age'=>21)); // exclude bob that has Age 21
     * @example $list = $list->exclude(array('Name'=>'bob, 'Age'=>array(21, 43))); // exclude bob with Age 21 or 43
     * @example $list = $list->exclude(array('Name'=>array('bob','phil'), 'Age'=>array(21, 43)));
     *          // bob age 21 or 43, phil age 21 or 43 would be excluded
     *
     * @param string|array
     * @param string [optional]
     * @return static<T>
     */
    public function exclude(...$args): static
    {
        $numberFuncArgs = count($args);
        $whereArguments = [];

        if ($numberFuncArgs == 1 && is_array($args[0])) {
            $whereArguments = $args[0];
        } elseif ($numberFuncArgs == 2) {
            $whereArguments[$args[0]] = $args[1];
        } else {
            throw new InvalidArgumentException('Incorrect number of arguments passed to exclude()');
        }

        return $this->alterDataQuery(function (DataQuery $query) use ($whereArguments) {
            $subquery = $query->disjunctiveGroup();

            foreach ($whereArguments as $field => $value) {
                $filter = $this->createSearchFilter($field, $value);
                $filter->exclude($subquery);
            }
        });
    }

    /**
     * Return a copy of this list which does not contain any items with any of these params
     *
     * Raw SQL is not accepted, only actual field names can be passed
     *
     * @example $list = $list->excludeAny('Name', 'bob'); // exclude bob from list
     * @example $list = $list->excludeAny('Name', array('aziz', 'bob'); // exclude aziz and bob from list
     * @example $list = $list->excludeAny(array('Name'=>'bob, 'Age'=>21)); // exclude bob or Age 21
     * @example $list = $list->excludeAny(array('Name'=>'bob, 'Age'=>array(21, 43))); // exclude bob or Age 21 or 43
     * @example $list = $list->excludeAny(array('Name'=>array('bob','phil'), 'Age'=>array(21, 43)));
     *          // bob, phil, 21 or 43 would be excluded
     *
     * @param string|array
     * @param string [optional]
     *
     * @return static<T>
     */
    public function excludeAny(...$args): static
    {
        $numberFuncArgs = count($args);
        $whereArguments = [];

        if ($numberFuncArgs == 1 && is_array($args[0])) {
            $whereArguments = $args[0];
        } elseif ($numberFuncArgs == 2) {
            $whereArguments[$args[0]] = $args[1];
        } else {
            throw new InvalidArgumentException('Incorrect number of arguments passed to excludeAny()');
        }

        return $this->alterDataQuery(function (DataQuery $dataQuery) use ($whereArguments) {
            foreach ($whereArguments as $field => $value) {
                $filter = $this->createSearchFilter($field, $value);
                $filter->exclude($dataQuery);
            }
            return $dataQuery;
        });
    }

    /**
     * Return a copy of this list which does not include items where $fieldToFilterBy matches values in $fieldFromOtherList from $list.
     *
     * If both fields are ID, the $list dataclass must be in the same class hierarchy as the dataclass in this list
     *
     * @param SS_List<DataObject> $list
     * @param string $fieldToFilterBy The name of the field in $this to exclude by
     * @param string $fieldFromOtherList The name of the field in $list to get exclude values from
     * @return static<T>
     * @throws InvalidArgumentException
     */
    public function excludeByList(SS_List $list, string $fieldToFilterBy = 'ID', string $fieldFromOtherList = 'ID'): static
    {
        return $this->filterOrExcludeByList($list, $fieldToFilterBy, $fieldFromOtherList, true);
    }

    /**
     * This method returns a copy of this list that does not contain any DataObjects that exists in $list
     *
     * The $list passed needs to contain the same dataclass as $this
     *
     * @param DataList<DataObject> $list
     * @return static<T>
     * @throws InvalidArgumentException
     * @deprecated 6.1.0 use excludeByList() instead.
     */
    public function subtract(DataList $list)
    {
        Deprecation::notice('6.1.0', 'Use excludeByList() instead.');
        return $this->excludeByList($list);
    }

    /**
     * Return a new DataList instance with an inner join clause added to this list's query.
     *
     * @param string $table Table name (unquoted and as escaped SQL)
     * @param string $onClause Escaped SQL statement, e.g. '"Table1"."ID" = "Table2"."ID"'
     * @param string $alias - if you want this table to be aliased under another name
     * @param int $order A numerical index to control the order that joins are added to the query; lower order values
     * will cause the query to appear first. The default is 20, and joins created automatically by the
     * ORM have a value of 10.
     * @param array $parameters Any additional parameters if the join is a parameterised subquery
     * @return static<T>
     */
    public function innerJoin($table, $onClause, $alias = null, $order = 20, $parameters = [])
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($table, $onClause, $alias, $order, $parameters) {
            $query->innerJoin($table, $onClause, $alias, $order, $parameters);
        });
    }

    /**
     * Return a new DataList instance with a left join clause added to this list's query.
     *
     * @param string $table Table name (unquoted and as escaped SQL)
     * @param string $onClause Escaped SQL statement, e.g. '"Table1"."ID" = "Table2"."ID"'
     * @param string $alias - if you want this table to be aliased under another name
     * @param int $order A numerical index to control the order that joins are added to the query; lower order values
     * will cause the query to appear first. The default is 20, and joins created automatically by the
     * ORM have a value of 10.
     * @param array $parameters Any additional parameters if the join is a parameterised subquery
     * @return static<T>
     */
    public function leftJoin($table, $onClause, $alias = null, $order = 20, $parameters = [])
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($table, $onClause, $alias, $order, $parameters) {
            $query->leftJoin($table, $onClause, $alias, $order, $parameters);
        });
    }

    /**
     * Return a new DataList instance with a right join clause added to this list's query.
     *
     * @param string $table Table name (unquoted and as escaped SQL)
     * @param string $onClause Escaped SQL statement, e.g. '"Table1"."ID" = "Table2"."ID"'
     * @param string $alias - if you want this table to be aliased under another name
     * @param int $order A numerical index to control the order that joins are added to the query; lower order values
     * will cause the query to appear first. The default is 20, and joins created automatically by the
     * ORM have a value of 10.
     * @param array $parameters Any additional parameters if the join is a parameterised subquery
     * @return static<T>
     */
    public function rightJoin($table, $onClause, $alias = null, $order = 20, $parameters = [])
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($table, $onClause, $alias, $order, $parameters) {
            $query->rightJoin($table, $onClause, $alias, $order, $parameters);
        });
    }

    /**
     * Return an array of the actual items that this DataList contains at this stage.
     * This is when the query is actually executed.
     * @return array<T>
     */
    public function toArray(): array
    {
        $results = [];

        foreach ($this as $item) {
            $results[] = $item;
        }

        return $results;
    }

    /**
     * Return this list as an array and every object it as an sub array as well
     */
    public function toNestedArray(): array
    {
        $result = [];

        foreach ($this as $item) {
            $result[] = $item->toMap();
        }

        return $result;
    }

    public function each(callable $callback): static
    {
        foreach ($this as $row) {
            $callback($row);
        }

        return $this;
    }

    public function debug(): string
    {
        $val = "<h2>" . static::class . "</h2><ul>";
        foreach ($this->toNestedArray() as $item) {
            $val .= "<li style=\"list-style-type: disc; margin-left: 20px\">" . Debug::text($item) . "</li>";
        }
        $val .= "</ul>";
        return $val;
    }

    /**
     * Returns a map of this list
     *
     * @param string $keyField - the 'key' field of the result array
     * @param string $titleField - the value field of the result array
     */
    public function map(string $keyField = 'ID', string $titleField = 'Title'): Map
    {
        return new Map($this, $keyField, $titleField);
    }

    /**
     * Create a DataObject from the given SQL row
     * If called without $row['ID'] set, then a new object will be created rather than rehydrated.
     *
     * @param array $row
     * @return T
     */
    public function createDataObject($row)
    {
        $class = $this->dataClass;

        if (empty($row['ClassName'])) {
            $row['ClassName'] = $class;
        }

        // Failover from RecordClassName to ClassName
        if (empty($row['RecordClassName'])) {
            $row['RecordClassName'] = $row['ClassName'];
        }

        // Instantiate the class mentioned in RecordClassName only if it exists, otherwise default to $this->dataClass
        if (class_exists($row['RecordClassName'] ?? '')) {
            $class = $row['RecordClassName'];
        }

        $creationType = empty($row['ID']) ? DataObject::CREATE_OBJECT : DataObject::CREATE_HYDRATED;

        $item = Injector::inst()->create($class, $row, $creationType, $this->getQueryParams());
        $this->setDataObjectEagerLoadedData($item);
        return $item;
    }

    private function setDataObjectEagerLoadedData(DataObject $item): void
    {
        // cache $item->ID at the top of this method to reduce calls to ModelData::__get()
        $itemID = $item->ID;
        foreach (array_keys($this->eagerLoadedData) as $relation) {
            if (array_key_exists($itemID, $this->eagerLoadedData[$relation])) {
                $item->setEagerLoadedData($relation, $this->eagerLoadedData[$relation][$itemID][$relation]);
            }
        }
    }

    /**
     * Get query parameters for this list.
     * These values will be assigned as query parameters to newly created objects from this list.
     *
     * @return array
     */
    public function getQueryParams()
    {
        return $this->dataQuery()->getQueryParams();
    }

    /**
     * Returns an Iterator for this DataList.
     * This function allows you to use DataLists in foreach loops
     * @return Traversable<T>
     */
    public function getIterator(): Traversable
    {
        $dataClass = $this->dataClass();
        $key = null;
        foreach ($this->getFinalisedQuery() as $row) {
            $record = null;

            // Cache the instantiated record if we're caching the query and there's an ID key
            if ($this->useCache && isset($row['ID'])) {
                if ($key === null) {
                    $key = $this->getCacheKey();
                }
                if (isset(DataList::$cachedQueries[$dataClass][$key]['records'][$row['ID']])) {
                    $record = DataList::$cachedQueries[$dataClass][$key]['records'][$row['ID']];
                } else {
                    $record = $this->createDataObject($row);
                    DataList::$cachedQueries[$dataClass][$key]['records'][$row['ID']] = $record;
                }
            } else {
                $record = $this->createDataObject($row);
            }

            yield $record;
        }

        // Re-set the finaliseQuery so that it can be re-executed
        $this->finalisedQuery = null;
        $this->eagerLoadedData = [];
    }

    /**
     * Returns the Query result for this DataList. Repeated calls will return
     * a cached result, unless the DataQuery underlying this list has been
     * modified
     *
     * @return Query
     * @internal This API may change in minor releases
     */
    protected function getFinalisedQuery()
    {
        if (!$this->finalisedQuery) {
            $this->finalisedQuery = $this->executeQuery();
        }

        return $this->finalisedQuery;
    }

    private function getEagerLoadVariables(string $relationChain, string $relationName, string $parentDataClass): array
    {
        $schema = DataObject::getSchema();

        $hasOneComponent = $schema->hasOneComponent($parentDataClass, $relationName);
        if ($hasOneComponent) {
            return [
                $hasOneComponent,
                'has_one',
                [
                    'joinField' => $relationName . 'ID',
                    'joinClass' => $hasOneComponent == DataObject::class ? $relationName . 'Class' : null,
                ],
            ];
        }
        $belongsToComponent = $schema->belongsToComponent($parentDataClass, $relationName);
        if ($belongsToComponent) {
            $joinField = $schema->getRemoteJoinField($parentDataClass, $relationName, 'belongs_to', $polymorphic);
            return [
                $belongsToComponent,
                'belongs_to',
                [
                    'joinField' => $joinField,
                    'polymorphic' => $polymorphic,
                    'parentClass' => $parentDataClass
                ],
            ];
        }
        $hasManyComponent = $schema->hasManyComponent($parentDataClass, $relationName);
        if ($hasManyComponent) {
            return [
                $hasManyComponent,
                'has_many',
                $schema->getRemoteJoinField($parentDataClass, $relationName, 'has_many'),
            ];
        }
        // this works for both many_many and belongs_many_many
        $manyManyComponent = $schema->manyManyComponent($parentDataClass, $relationName);
        if ($manyManyComponent) {
            $manyManyComponent['extraFields'] = $schema->manyManyExtraFieldsForComponent($parentDataClass, $relationName) ?: [];
            if (is_a($manyManyComponent['relationClass'], ManyManyThroughList::class, true)) {
                $manyManyComponent['joinClass'] = $manyManyComponent['join'];
                $manyManyComponent['join'] = $schema->baseDataTable($manyManyComponent['joinClass']);
            } else {
                $manyManyComponent['joinClass'] = null;
            }
            return [
                $manyManyComponent['childClass'],
                'many_many',
                $manyManyComponent,
            ];
        }

        throw new InvalidArgumentException("Invalid relation passed to eagerLoad() - $relationChain");
    }

    /**
     * Get the key that will be used to identify this query for caching purposes.
     */
    protected function getCacheKey(): string
    {
        return $this->dataQuery->getCacheKey() . '_' . sha1(serialize($this->eagerLoadRelationChains));
    }

    private function executeQuery(): Query
    {
        $query = $this->dataQuery->execute();
        $this->fetchEagerLoadRelations($query);
        return $query;
    }

    private function fetchEagerLoadRelations(Query $query): void
    {
        if (empty($this->eagerLoadRelationChains)) {
            return;
        }
        if ($query->numRecords() < 1) {
            return;
        }

        // Used cached data if we have it
        if ($this->useCache) {
            $dataClass = $this->dataClass();
            $cacheKey = $this->getCacheKey();
            if (isset(DataList::$cachedQueries[$dataClass][$cacheKey])) {
                $this->eagerLoadedData = DataList::$cachedQueries[$dataClass][$cacheKey]['eagerloadedData'];
                return;
            }
        }

        $topLevelIDs = $query->column('ID');
        foreach ($this->eagerLoadRelationChains as $relationChain) {
            $parentDataClass = $this->dataClass();
            $parentIDs = $topLevelIDs;
            $parentRelationData = $query;
            $chainToDate = [];
            $polymorphicEncountered = false;
            foreach (explode('.', $relationChain) as $relationName) {
                // Skip sub relations if no parent IDs are available
                if (empty($parentIDs)) {
                    break;
                }
                if ($polymorphicEncountered) {
                    $polymorphicRelation = $chainToDate[array_key_last($chainToDate)];
                    throw new InvalidArgumentException(
                        "Invalid relation passed to eagerLoad() - $relationChain. Further nested relations are not supported after polymorphic has_one relation $polymorphicRelation."
                    );
                }
                /** @var Query|array<DataObject|EagerLoadedList> $parentRelationData */
                $chainToDate[] = $relationName;
                list(
                    $relationDataClass,
                    $relationType,
                    $relationComponent,
                ) = $this->getEagerLoadVariables($relationChain, $relationName, $parentDataClass);

                switch ($relationType) {
                    case 'has_one':
                        list($parentRelationData, $parentIDs) = $this->fetchEagerLoadHasOne(
                            $parentRelationData,
                            $relationComponent,
                            $relationDataClass,
                            implode('.', $chainToDate),
                            $relationName,
                            $relationType
                        );
                        if ($relationComponent['joinClass']) {
                            $polymorphicEncountered = true;
                        }
                        break;
                    case 'belongs_to':
                        list($parentRelationData, $parentIDs) = $this->fetchEagerLoadBelongsTo(
                            $parentRelationData,
                            $parentIDs,
                            $relationComponent,
                            $relationDataClass,
                            implode('.', $chainToDate),
                            $relationName,
                            $relationType
                        );
                        break;
                    case 'has_many':
                        list($parentRelationData, $parentIDs) = $this->fetchEagerLoadHasMany(
                            $parentRelationData,
                            $parentIDs,
                            $relationComponent,
                            $relationDataClass,
                            implode('.', $chainToDate),
                            $relationName,
                            $relationType
                        );
                        break;
                    case 'many_many':
                        list($parentRelationData, $parentIDs) = $this->fetchEagerLoadManyMany(
                            $parentRelationData,
                            $relationComponent,
                            $parentIDs,
                            $relationDataClass,
                            implode('.', $chainToDate),
                            $relationName,
                            $parentDataClass,
                            $relationType
                        );
                        break;
                    default:
                        throw new LogicException("Unexpected relation type $relationType");
                }
                $parentDataClass = $relationDataClass;
            }
        }

        // Cached data if we need it
        if ($this->useCache) {
            DataList::$cachedQueries[$this->dataClass()][$cacheKey]['eagerloadedData'] = $this->eagerLoadedData;
        }
    }

    private function fetchEagerLoadHasOne(
        Query|array $parents,
        array $hasOneRelation,
        string $relationDataClass,
        string $relationChain,
        string $relationName,
        string $relationType
    ): array {
        // Throw exception if developers try to manipulate a has_one relation as a list
        if ($this->eagerLoadAllRelations[$relationChain] !== null) {
            throw new LogicException("Cannot manipulate eagerloading query for $relationType relation $relationName");
        }

        $hasOneIDField = $hasOneRelation['joinField'];
        $hasOneClassField = $hasOneRelation['joinClass'];

        $fetchedIDs = [];
        $addTo = [];

        // Find which IDs to add, and where each fetched should be added to
        foreach ($parents as $parentData) {
            if (is_array($parentData)) {
                // $parentData represents a record in this DataList
                $hasOneID = $parentData[$hasOneIDField];

                if ($hasOneID) {
                    // Class field is only set for polymorphic has_one relations
                    $hasOneClass = $hasOneClassField ? $parentData[$hasOneClassField] : $relationDataClass;

                    $fetchedIDs[$hasOneClass][$hasOneID] = $hasOneID;
                    $addTo[$hasOneClass][$hasOneID][] = $parentData['ID'];
                }
            } elseif ($parentData instanceof DataObject) {
                // $parentData represents another has_one record
                $hasOneID = $parentData->$hasOneIDField;

                if ($hasOneID) {
                    // Class field is only set for polymorphic has_one relations
                    $hasOneClass = $hasOneClassField ? $parentData->$hasOneClassField : $relationDataClass;

                    $fetchedIDs[$hasOneClass][$hasOneID] = $hasOneID;
                    $addTo[$hasOneClass][$hasOneID][] = $parentData;
                }
            } elseif ($parentData instanceof EagerLoadedList) {
                // $parentData represents a has_many or many_many relation
                foreach ($parentData->getRows() as $parentRow) {
                    // $parentData represents another has_one record
                    $hasOneID = $parentRow[$hasOneIDField];

                    if ($hasOneID) {
                        // Class field is only set for polymorphic has_one relations
                        $hasOneClass = $hasOneClassField ? $parentRow[$hasOneClassField] : $relationDataClass;

                        $fetchedIDs[$hasOneClass][$hasOneID] = $hasOneID;
                        $addTo[$hasOneClass][$hasOneID][] = ['ID' => $parentRow['ID'], 'list' => $parentData];
                    }
                }
            } else {
                throw new LogicException("Invalid parent for eager loading $relationType relation $relationName");
            }
        }

        $fetchedRecords = [];

        foreach ($fetchedIDs as $class => $ids) {
            foreach (DataObject::get($class)->byIDs($ids) as $fetched) {
                $fetchedRecords[] = $fetched;

                if (isset($addTo[$class][$fetched->ID])) {
                    foreach ($addTo[$class][$fetched->ID] as $addHere) {
                        if ($addHere instanceof DataObject) {
                            $addHere->setEagerLoadedData($relationName, $fetched);
                        } elseif (is_array($addHere)) {
                            $addHere['list']->addEagerLoadedData($relationName, $addHere['ID'], $fetched);
                        } else {
                            $this->eagerLoadedData[$relationChain][$addHere][$relationName] = $fetched;
                        }
                    }
                } else {
                    throw new LogicException("Couldn't find parent for record $class on $relationType relation $relationName");
                }
            }
        }

        // NOTE: Unlike the other relation types, we don't have to explicitly fill empty DataObject records
        // into the has_one components - DataObject does that for us in getComponent() without any extra
        // db calls.

        // fetchEagerLoadRelations expects these to be flat arrays if the relation is not polymorphic
        if (!$hasOneClassField) {
            return [$fetchedRecords, $fetchedIDs[$relationDataClass] ?? []];
        }
        return [$fetchedRecords, $fetchedIDs];
    }

    private function fetchEagerLoadBelongsTo(
        Query|array $parents,
        array $parentIDs,
        array $component,
        string $relationDataClass,
        string $relationChain,
        string $relationName,
        string $relationType
    ): array {
        // Throw exception if developers try to manipulate a belongs_to relation as a list
        if ($this->eagerLoadAllRelations[$relationChain] !== null) {
            throw new LogicException("Cannot manipulate eagerloading query for $relationType relation $relationName");
        }

        $belongsToIDField = $component['joinField'];
        // Get ALL of the items for this relation up front, for ALL of the parents
        // Fetched as an array to avoid sporadic additional queries when the DataList is looped directly
        $fetchedRecords = DataObject::get($relationDataClass)->filter([$belongsToIDField => $parentIDs])->toArray();
        $fetchedIDs = [];
        $foundParentIDs = [];
        $parentMap = $this->getEagerLoadParentMap($parents, $parentIDs, $relationName, $relationType);

        // Add fetched record to the correct place
        foreach ($fetchedRecords as $fetched) {
            $fetchedIDs[] = $fetched->ID;
            $parentID = $fetched->$belongsToIDField;
            $foundParentIDs[] = $parentID;
            $this->addEagerLoadedDataToParent($parentMap, $parentID, $relationChain, $relationName, $fetched, $relationType);
        }

        // Load empty DataObject records into any parents which have no child records
        $missingParentIDs = array_diff($parentIDs, $foundParentIDs);
        $this->fillEmptyEagerLoadedRelations(
            $parentMap,
            $missingParentIDs,
            $relationChain,
            $relationName,
            $relationType,
            $relationDataClass,
            null,
            $component
        );

        return [$fetchedRecords, $fetchedIDs];
    }

    private function fetchEagerLoadHasMany(
        Query|array $parents,
        array $parentIDs,
        string $hasManyIDField,
        string $relationDataClass,
        string $relationChain,
        string $relationName,
        string $relationType
    ): array {
        $fetchList = DataObject::get($relationDataClass)->filter([$hasManyIDField => $parentIDs]);
        $fetchList = $this->manipulateEagerLoadingQuery($fetchList, $relationChain, $relationType);
        // Get ALL of the items for this relation up front, for ALL of the parents
        // Fetched as an array to avoid sporadic additional queries when the DataList is looped directly
        $fetchedRows = $fetchList->getFinalisedQuery();
        $fetchedIDs = [];
        $eagerLoadedLists = [];
        $parentMap = $this->getEagerLoadParentMap($parents, $parentIDs, $relationName, $relationType);

        // Store the children in an EagerLoadedList against the correct parent
        foreach ($fetchedRows as $row) {
            $fetchedIDs[] = $row['ID'];
            $parentID = $row[$hasManyIDField];
            if (isset($eagerLoadedLists[$parentID])) {
                $eagerLoadedList = $eagerLoadedLists[$parentID];
            } else {
                // If we haven't created a list yet, create it and add it to the correct parent list/record
                $eagerLoadedList = EagerLoadedList::create($relationDataClass, HasManyList::class, $parentID);
                $eagerLoadedLists[$parentID] = $eagerLoadedList;
                $this->addEagerLoadedDataToParent($parentMap, $parentID, $relationChain, $relationName, $eagerLoadedList, $relationType);
            }
            // Add this row to the list
            $eagerLoadedList->addRow($row);
        }

        // Load empty EagerLoadedLists into any parents which have no child records
        $missingParentIDs = array_diff($parentIDs, array_keys($eagerLoadedLists));
        $this->fillEmptyEagerLoadedRelations(
            $parentMap,
            $missingParentIDs,
            $relationChain,
            $relationName,
            $relationType,
            $relationDataClass,
            HasManyList::class
        );

        return [$eagerLoadedLists, $fetchedIDs];
    }

    private function fetchEagerLoadManyMany(
        Query|array $parents,
        array $manyManyLastComponent,
        array $parentIDs,
        string $relationDataClass,
        string $relationChain,
        string $relationName,
        string $parentDataClass,
        string $relationType
    ): array {
        $parentIDField = $manyManyLastComponent['parentField'];
        $childIDField = $manyManyLastComponent['childField'];
        $joinTable = $manyManyLastComponent['join'];
        $extraFields = $manyManyLastComponent['extraFields'];
        $joinClass = $manyManyLastComponent['joinClass'];
        $fetchedRowsArray = [];
        $fetchedIDs = [];
        $eagerLoadedLists = [];

        // Use a real RelationList here so that the extraFields and join record are correctly fetched for all relations
        // There's a lot of special handling for things like DBComposite extra fields, etc.
        if ($joinClass !== null) {
            // many_many_through
            $relationList = ManyManyThroughList::create(
                $relationDataClass,
                $joinClass,
                $childIDField,
                $parentIDField,
                $extraFields,
                $relationDataClass,
                $parentDataClass
            );
        } else {
            // many_many + belongs_many_many
            $relationList = ManyManyList::create(
                $relationDataClass,
                $joinTable,
                $childIDField,
                $parentIDField,
                $extraFields
            );
        }
        $relationListClass = get_class($relationList);

        // Get ALL of the items for this relation up front, for ALL of the parents
        $fetchList = $relationList->forForeignID($parentIDs);
        $fetchList = $this->manipulateEagerLoadingQuery($fetchList, $relationChain, $relationType);
        $fetchedRows = $fetchList->getFinalisedQuery();

        foreach ($fetchedRows as $row) {
            $fetchedRowsArray[$row['ID']] = $row;
            $fetchedIDs[] = $row['ID'];
        }

        // Get the join records so we can correctly identify which children belong to which parents
        // If there are no parents and no children, skip this to avoid an error (and to skip an unnecessary DB call)
        // Note that $joinRows also holds extra fields data
        $joinRows = [];
        if (!empty($parentIDs) && !empty($fetchedIDs)) {
            // Use sortByField to generate the ORDER BY clause
            $orderByClause = DB::get_conn()->sortByField($childIDField, $fetchedIDs);

            // Build the query with the order clause
            $joinQuery = 'SELECT * FROM "' . $joinTable
                // Only get joins relevant for the parent list
                . '" WHERE "' . $parentIDField . '" IN (' . implode(',', $parentIDs) . ')'
                // Exclude any children that got filtered out
                . ' AND "' . $childIDField . '" IN (' . implode(',', $fetchedIDs) . ')'
                // Respect sort order of fetched items
                . ' ORDER BY ' . $orderByClause;

            // Execute the query
            $joinRows = DB::query($joinQuery);
        }

        $parentMap = $this->getEagerLoadParentMap($parents, $parentIDs, $relationName, $relationType);

        // Store the children in an EagerLoadedList against the correct parent
        foreach ($joinRows as $row) {
            $parentID = $row[$parentIDField];
            $childID = $row[$childIDField];
            $relationItem = $fetchedRowsArray[$childID];

            if (isset($eagerLoadedLists[$parentID])) {
                $eagerLoadedList = $eagerLoadedLists[$parentID];
            } else {
                // If we haven't created a list yet, create it and add it to the correct parent list/record
                $eagerLoadedList = EagerLoadedList::create($relationDataClass, $relationListClass, $parentID, $manyManyLastComponent);
                $eagerLoadedLists[$parentID] = $eagerLoadedList;
                $this->addEagerLoadedDataToParent($parentMap, $parentID, $relationChain, $relationName, $eagerLoadedList, $relationType);
            }
            // Add this row to the list
            $eagerLoadedList->addRow($relationItem);
        }

        // Load empty EagerLoadedLists into any parents which have no child records
        $missingParentIDs = array_diff($parentIDs, array_keys($eagerLoadedLists));
        $this->fillEmptyEagerLoadedRelations(
            $parentMap,
            $missingParentIDs,
            $relationChain,
            $relationName,
            $relationType,
            $relationDataClass,
            $relationListClass,
            $manyManyLastComponent
        );

        return [$eagerLoadedLists, $fetchedIDs];
    }

    /**
     * Map each parent ID to the places that eager loaded data for that parent must be added to.
     * Build this map one time for each relation, so that each lookup does not iterate over all the parents.
     *
     * A value of true means the parent is a record in this DataList.
     *
     * @param array $parentIDs IDs of all records in $parents
     * @return array<int, array<true|DataObject|EagerLoadedList>>
     */
    private function getEagerLoadParentMap(
        Query|array $parents,
        array $parentIDs,
        string $relationName,
        string $relationType
    ): array {
        // $parents represents the records in this DataList.
        // Use the known IDs so that we do not iterate over the query again.
        if ($parents instanceof Query) {
            return array_fill_keys($parentIDs, [true]);
        }
        $parentMap = [];
        foreach ($parents as $parentData) {
            if ($parentData instanceof DataObject) {
                // $parentData represents another has_one record
                $parentMap[$parentData->ID] ??= [$parentData];
            } elseif ($parentData instanceof EagerLoadedList) {
                // $parentData represents a has_many or many_many relation.
                // The parent might be in multiple relation lists.
                foreach ($parentData->column('ID') as $id) {
                    $parentMap[$id][] = $parentData;
                }
            } else {
                throw new LogicException("Invalid parent for eager loading $relationType relation $relationName");
            }
        }
        return $parentMap;
    }

    /**
     * Adds eager loaded data to the correct parent list or record
     *
     * @param array<int, array<true|DataObject|EagerLoadedList>> $parentMap from getEagerLoadParentMap()
     */
    private function addEagerLoadedDataToParent(
        array $parentMap,
        int $parentID,
        string $relationChain,
        string $relationName,
        DataObject|EagerLoadedList $eagerLoadedData,
        string $relationType
    ): void {
        if (empty($parentMap[$parentID])) {
            throw new LogicException("Couldn't find parent for $relationType relation $relationName");
        }

        foreach ($parentMap[$parentID] as $parent) {
            if ($parent === true) {
                $this->eagerLoadedData[$relationChain][$parentID][$relationName] = $eagerLoadedData;
            } elseif ($parent instanceof DataObject) {
                $parent->setEagerLoadedData($relationName, $eagerLoadedData);
            } else {
                $parent->addEagerLoadedData($relationName, $parentID, $eagerLoadedData);
            }
        }
    }

    /**
     * NOTE: Do not change `DataList` to `static` in this method signature.
     * Subclasses of DataList must still accept DataList arguments and return DataList!
     */
    private function manipulateEagerLoadingQuery(
        DataList $fetchList,
        string $relationChain,
        string $relationType
    ): DataList {
        $filterCallback = $this->eagerLoadAllRelations[$relationChain];
        if ($filterCallback !== null) {
            $fetchList = $filterCallback($fetchList);
        }
        if (!($fetchList instanceof DataList)) {
            throw new LogicException(
                "Eagerloading callback for $relationType relation $relationChain must return a DataList."
            );
        }
        $limit = $fetchList->dataQuery->query()->getLimit();
        if (!empty($limit) && ($limit['start'] !== 0 || $limit['limit'] !== null)) {
            throw new LogicException(
                "Cannot apply limit to eagerloaded data for $relationType relation $relationChain."
            );
        }
        return $fetchList;
    }

    private function fillEmptyEagerLoadedRelations(
        array $parentMap,
        array $missingParentIDs,
        string $relationChain,
        string $relationName,
        string $relationType,
        string $relationDataClass,
        ?string $relationListClass = null,
        ?array $component = null
    ): void {
        foreach ($missingParentIDs as $id) {
            // Build the empty list or record
            switch ($relationType) {
                case 'has_one':
                    $dummyData = Injector::inst()->create($relationDataClass);
                    break;
                case 'belongs_to':
                    $dummyData = Injector::inst()->create($relationDataClass);
                    $joinField = $component['joinField'];
                    if ($component['polymorphic']) {
                        $dummyData->{$joinField . 'ID'} = $id;
                        $dummyData->{$joinField . 'Class'} = $component['parentClass'];
                    } else {
                        $dummyData->$joinField = $id;
                    }
                    break;
                case 'has_many':
                    $dummyData = EagerLoadedList::create($relationDataClass, $relationListClass, $id);
                    break;
                case 'many_many':
                    $dummyData = EagerLoadedList::create($relationDataClass, $relationListClass, $id, $component);
                    break;
                default:
                    throw new LogicException("Unexpected relation type $relationType");
            }
            // Add the empty list or record to this parent
            $this->addEagerLoadedDataToParent($parentMap, $id, $relationChain, $relationName, $dummyData, $relationType);
        }
    }

    /**
     * Eager load relations for DataObjects in this DataList including nested relations
     *
     * Eager loading alleviates the N + 1 problem by querying the nested relationship tables before they are
     * needed using a single large `WHERE ID in ($ids)` SQL query instead of many `WHERE RelationID = $id` queries.
     *
     * You can specify nested relations by using dot notation, and you can also pass in multiple relations.
     * When specifying nested relations there is a maximum of 3 levels of relations allowed i.e. 2 dots
     *
     * Examples:
     * <code>
     * $myDataList->eagerLoad('MyRelation.NestedRelation.EvenMoreNestedRelation', 'DifferentRelation')
     * </code>
     *
     * <code>
     * $myDataList->eagerLoad([
     *     'MyRelation.NestedRelation.EvenMoreNestedRelation',
     *     'DifferentRelation' => fn (DataList $list) => $list->filter($filterArgs),
     * ]);
     * </code>
     *
     * IMPORTANT: Calling eagerLoad() will cause any relations on DataObjects to be returned as an EagerLoadedList
     * instead of a subclass of DataList such as HasManyList i.e. MyDataObject->MyHasManyRelation() returns an EagerLoadedList
     *
     * @return static<T>
     */
    public function eagerLoad(...$relationChains): static
    {
        $list = clone $this;

        // If an array is passed in directly, treat it as though $relationChains wasn't spread.
        if (count($relationChains) === 1 && is_array($relationChains[array_key_first($relationChains)])) {
            $relationChains = $relationChains[array_key_first($relationChains)];
        }

        foreach ($relationChains as $relationChain => $callback) {
            // Allow non-associative arrays
            if (is_numeric($relationChain)) {
                $relationChain = $callback;
                $callback = null;
            }

            // Reject non-callable in associative array
            if ($callback !== null && !is_callable($callback)) {
                throw new LogicException(
                    'Value of associative array must be a callable.'
                    . 'If you don\'t want to pre-filter the list, use an indexed array.'
                );
            }

            // Don't add any relations we've added before.
            // Note we explicitly cannot use `isset` here, because most of the values are set to `null`.
            if (array_key_exists($relationChain, $list->eagerLoadAllRelations)) {
                continue;
            }
            $parts = explode('.', $relationChain);
            $count = count($parts);
            if ($count > 3) {
                $message = "Eager loading only supports up to 3 levels of nesting, passed $count levels - $relationChain";
                throw new InvalidArgumentException($message);
            }
            // Remove any smaller parts of chains and only keep the longest chain for each set of relations
            // e.g. for "Players.Teams.Coaches" we want to make sure to remove these duplicates:
            // "Players" and "Players.Teams"
            $usedParts = [];
            foreach ($parts as $part) {
                $usedParts[] = $part;
                $item = implode('.', $usedParts);
                unset($list->eagerLoadRelationChains[$item]);
                // Keep track of what we've seen before so we don't accidentally add a level 1 relation
                // (e.g. "Players") to the chains list when we already have it as part of a longer chain
                // (e.g. "Players.Teams")
                $list->eagerLoadAllRelations[$item] ??= null;
            }
            // Set the callback for this chain
            $list->eagerLoadAllRelations[$relationChain] = $callback;
            // Set the relation chain to be loaded
            $list->eagerLoadRelationChains[$relationChain] = $relationChain;
        }
        return $list;
    }

    /**
     * Return the number of items in this DataList
     */
    public function count(): int
    {
        if ($this->finalisedQuery) {
            return $this->finalisedQuery->numRecords();
        }

        return $this->dataQuery->count();
    }

    /**
     * Return the maximum value of the given field in this DataList
     *
     * @param string $fieldName
     * @return mixed
     */
    public function max($fieldName)
    {
        return $this->dataQuery->max($fieldName);
    }

    /**
     * Return the minimum value of the given field in this DataList
     *
     * @param string $fieldName
     * @return mixed
     */
    public function min($fieldName)
    {
        return $this->dataQuery->min($fieldName);
    }

    /**
     * Return the average value of the given field in this DataList
     *
     * @param string $fieldName
     * @return mixed
     */
    public function avg($fieldName)
    {
        return $this->dataQuery->avg($fieldName);
    }

    /**
     * Return the sum of the values of the given field in this DataList
     *
     * @param string $fieldName
     * @return mixed
     */
    public function sum($fieldName)
    {
        return $this->dataQuery->sum($fieldName);
    }


    /**
     * Returns the first item in this DataList
     * @return T|null
     */
    public function first(): ?DataObject
    {
        // We need to trigger eager loading by iterating over the list, rather than just fetching
        // the first row from the dataQuery.
        // This limit and offset logic mimics that $this->dataQuery->firstRow() would ultimately do.
        $limitOffset = $this->dataQuery->query()->getLimit() ?? [];
        $offset =  array_key_exists('start', $limitOffset) ? $limitOffset['start'] : 0;
        foreach ($this->limit(1, $offset) as $record) {
            return $record;
        }
        return null;
    }

    /**
     * Returns the last item in this DataList
     * @return T|null
     */
    public function last(): ?DataObject
    {
        // We need to trigger eager loading by iterating over the list, rather than just fetching
        // the last row from the dataQuery.
        // This limit and offset logic mimics that $this->dataQuery->lastRow() would ultimately do.
        $limitOffset = $this->dataQuery->query()->getLimit() ?? [];
        $offset =  array_key_exists('start', $limitOffset) ? $limitOffset['start'] : 0;
        $index = max($this->count() + $offset - 1, 0);
        foreach ($this->limit(1, $index) as $record) {
            return $record;
        }
        return null;
    }

    /**
     * Returns true if this DataList has items
     */
    public function exists(): bool
    {
        return $this->dataQuery->exists();
    }

    /**
     * Find the first DataObject of this DataList where the given key = value
     *
     * @return T|null
     */
    public function find(string $key, mixed $value): ?DataObject
    {
        return $this->filter($key, $value)->first();
    }

    /**
     * Restrict the columns to fetch into this DataList
     *
     * @param array $queriedColumns
     * @return static<T>
     */
    public function setQueriedColumns($queriedColumns)
    {
        return $this->alterDataQuery(function (DataQuery $query) use ($queriedColumns) {
            $query->setQueriedColumns($queriedColumns);
        });
    }

    public function byIDs(array $ids): static
    {
        return $this->filter('ID', $ids);
    }

    /**
     * Return the first DataObject with the given ID
     *
     * @return T|null
     */
    public function byID(mixed $id): ?DataObject
    {
        return $this->filter('ID', $id)->first();
    }

    /**
     * Returns an array of a single field value for all items in the list.
     */
    public function column(string $colName = "ID"): array
    {
        if ($this->finalisedQuery) {
            $finalisedQuery = clone $this->finalisedQuery;
            return $finalisedQuery->distinct(false)->column($colName);
        }

        $dataQuery = clone $this->dataQuery;
        return $dataQuery->distinct(false)->column($colName);
    }

    /**
     * Returns a unique array of a single field value for all items in the list.
     *
     * @param string $colName
     * @return array
     */
    public function columnUnique(string $colName = "ID"): array
    {
        return $this->dataQuery->distinct(true)->column($colName);
    }

    // Member altering methods

    /**
     * Sets the ComponentSet to be the given ID list.
     * Records will be added and deleted as appropriate.
     *
     * @param array<int> $idList List of IDs.
     */
    public function setByIDList($idList)
    {
        // Track current data
        $has = array_fill_keys($this->sort(null)->column('ID'), true);

        // Keep track of items to delete
        $itemsToDelete = $has;

        // add items in the list
        // $id is the database ID of the record
        if ($idList) {
            foreach ($idList as $id) {
                unset($itemsToDelete[$id]);
                if ($id && !isset($has[$id])) {
                    $this->add($id);
                }
            }
        }

        // Remove any items that haven't been mentioned
        $this->removeMany(array_keys($itemsToDelete ?? []));
    }

    /**
     * Returns an array with both the keys and values set to the IDs of the records in this list.
     * Does not respect sort order. Use ->column("ID") to get an ID list with the current sort.
     *
     * @return array<int>
     * @deprecated 6.2.0 Use `$list->sort(null)->column('ID')` instead.
     */
    public function getIDList()
    {
        Deprecation::notice('6.2.0', 'Use `$list->sort(null)->column(\'ID\')` instead.');
        $ids = $this->column("ID");
        return $ids ? array_combine($ids, $ids) : [];
    }

    /**
     * Returns a HasManyList or ManyMany list representing the querying of a relation across all
     * objects in this data list.  For it to work, the relation must be defined on the data class
     * that you used to create this DataList.
     *
     * Example: Get members from all Groups:
     *
     *     DataList::Create(\SilverStripe\Security\Group::class)->relation("Members")
     *
     * @param string $relationName
     * @return RelationList
     */
    public function relation($relationName)
    {
        $ids = $this->column('ID');
        $singleton = DataObject::singleton($this->dataClass);
        /** @var RelationList $relation */
        $relation = $singleton->$relationName($ids);
        return $relation;
    }

    public function dbObject(string $fieldName): ?DBField
    {
        return singleton($this->dataClass)->dbObject($fieldName);
    }

    /**
     * Add a number of items to the component set.
     *
     * @param array<DataObject> $items Items to add, as either DataObjects or IDs.
     * @return static<T>
     */
    public function addMany($items)
    {
        foreach ($items as $item) {
            $this->add($item);
        }
        return $this;
    }

    /**
     * Remove the items from this list with the given IDs
     *
     * @param array<int> $idList
     * @return static<T>
     */
    public function removeMany($idList)
    {
        foreach ($idList as $id) {
            $this->removeByID($id);
        }
        return $this;
    }

    /**
     * Remove every element in this DataList matching the given $filter.
     *
     * @param string|array $filter - a sql type where filter
     * @return static<T>
     */
    public function removeByFilter($filter)
    {
        // Disabling sort improves performance
        foreach ($this->sort(null)->where($filter) as $item) {
            $this->remove($item);
        }
        return $this;
    }

    /**
     * Shuffle the datalist using a random function provided by the SQL engine
     *
     * @return static<T>
     */
    public function shuffle()
    {
        return $this->orderBy(DB::get_conn()->random());
    }

    /**
     * Remove every element in this DataList.
     *
     * @return static<T>
     */
    public function removeAll()
    {
        // Disabling sort improves performance
        foreach ($this->sort(null) as $item) {
            $this->remove($item);
        }
        return $this;
    }

    /**
     * This method are overloaded by HasManyList and ManyMany list to perform more sophisticated
     * list manipulation
     *
     * @param DataObject|int $item
     */
    public function add(mixed $item): void
    {
        // Nothing needs to happen by default
        // Some subclasses (e.g. relation lists) may implement this method.
    }

    /**
     * Return a new item to add to this DataList.
     *
     * @param array $initialFields
     * @return T
     */
    public function newObject($initialFields = null)
    {
        $class = $this->dataClass;
        return Injector::inst()->create($class, $initialFields, false);
    }

    /**
     * Remove this item by deleting it
     *
     * @param DataObject $item
     */
    public function remove(mixed $item)
    {
        if (!is_a($item, $this->dataClass)) {
            throw new InvalidArgumentException('Item must be an instance of ' . $this->dataClass);
        }
        // By default, we remove an item from a DataList by deleting it.
        $this->removeByID($item->ID);
    }

    /**
     * Remove an item from this DataList by ID
     * There is no return type defined as different subclasses may return different types
     *
     * @param int $itemID The primary ID
     */
    public function removeByID($itemID)
    {
        $item = $this->byID($itemID);

        if ($item) {
            $item->delete();
        }
    }

    /**
     * Reverses a list of items.
     *
     * @return static<T>
     */
    public function reverse(): static
    {
        return $this->alterDataQuery(function (DataQuery $query) {
            $query->reverseSort();
        });
    }

    /**
     * Returns whether an item with $key exists
     */
    public function offsetExists(mixed $key): bool
    {
        return ($this->limit(1, $key)->first() != null);
    }

    /**
     * Returns item stored in list with index $key
     *
     * @return T|null
     */
    public function offsetGet(mixed $key): ?DataObject
    {
        return $this->limit(1, $key)->first();
    }

    /**
     * Set an item with the key in $key
     * @throws BadMethodCallException
     */
    public function offsetSet(mixed $key, mixed $value): void
    {
        throw new BadMethodCallException("Can't alter items in a DataList using array-access");
    }

    /**
     * Unset an item with the key in $key
     *
     * @throws BadMethodCallException
     */
    public function offsetUnset(mixed $key): void
    {
        throw new BadMethodCallException("Can't alter items in a DataList using array-access");
    }

    /**
     * Iterate over this DataList in "chunks". This will break the query in smaller subsets and avoid loading the entire
     * result set in memory at once. Beware not to perform any operations on the results that might alter the return
     * order. Otherwise, you might break subsequent chunks.
     *
     * You also can not define a custom limit or offset when using the chunk method.
     *
     * @param int $chunkSize
     * @throws InvalidArgumentException If `$chunkSize` has an invalid size.
     * @return iterable<T>
     */
    public function chunkedFetch(int $chunkSize = 1000): iterable
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException(sprintf(
                '%s::%s: chunkSize must be greater than or equal to 1',
                __CLASS__,
                __METHOD__
            ));
        }

        $currentChunk = 0;

        // Keep looping until we run out of chunks
        while ($chunk = $this->limit($chunkSize, $chunkSize * $currentChunk)) {
            // Loop over all the item in our chunk
            $count = 0;
            foreach ($chunk as $item) {
                $count++;
                yield $item;
            }

            if ($count < $chunkSize) {
                // If our last chunk had less item than our chunkSize, we've reach the end.
                break;
            }

            $currentChunk++;
        }
    }

    /**
     * Prepopulate any extension caches with the current dataclass and IDs of records
     *
     * Note that because this calls column() and may result in other database queries based on
     * the IDs that returns, this should be called after all filtering, etc has already
     * been set for this list.
     */
    public function prepopulateCaches(): void
    {
        // Sorting is only skipped when it can't change which records are in the list. With a limit,
        // as on a page of a GridField, it decides which records those are.
        $list = $this->dataQuery()->query()->getLimit() ? $this : $this->sort(null);
        $ids = $list->column('ID');
        $this->extend('onPrepopulateCaches', $ids);
    }

    /**
     * Shared logic for filterByList() and excludeByList()
     */
    private function filterOrExcludeByList(SS_List $list, string $fieldToFilterBy, string $fieldFromOtherList, bool $isExclude): static
    {
        $thisDataClass = $this->dataClass();
        $listDataClass = $this->getDataClassFromList($list);
        if ($fieldToFilterBy === 'ID'
            && $fieldFromOtherList === 'ID'
            && !is_a($thisDataClass, $listDataClass, true)
            && !is_a($listDataClass, $thisDataClass, true)
        ) {
            throw new InvalidArgumentException('If both columns are ID, the $list dataclass must be in the same class hierarchy as the dataclass in this list');
        }
        // Try to filter/exclude by the list with a subquery for best performance
        if ($list instanceof DataList) {
            return $this->alterDataQuery(function (DataQuery $query) use ($list, $fieldToFilterBy, $fieldFromOtherList, $isExclude) {
                if ($isExclude) {
                    $query->excludeByQuery($list->dataQuery(), $fieldToFilterBy, $fieldFromOtherList);
                } else {
                    $query->filterByQuery($list->dataQuery(), $fieldToFilterBy, $fieldFromOtherList);
                }
            });
        }
        // Fall back to regular filtering/excluding
        $columnFromList = $list->columnUnique($fieldFromOtherList);
        if ($isExclude) {
            return $this->exclude($fieldToFilterBy, $columnFromList);
        }
        return $this->filter($fieldToFilterBy, $columnFromList);
    }

    /**
     * Get the class of items that the list holds, or null for lists with non-objects
     */
    private function getDataClassFromList(SS_List $list): ?string
    {
        if (ClassInfo::hasMethod($list, 'dataClass')) {
            return $list->dataClass();
        }
        // Assume all items in the list have the same class, like ArrayList does.
        $item = $list->first();
        if (is_object($item)) {
            return get_class($item);
        }
        return null;
    }
}
