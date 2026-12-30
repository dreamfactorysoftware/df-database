<?php

namespace DreamFactory\Core\Database\Resources;

use DreamFactory\Core\Components\DataValidator;
use DreamFactory\Core\Components\Service2ServiceRequest;
use DreamFactory\Core\Database\Components\BinaryUrlReader;
use DreamFactory\Core\Database\Components\TableDescribeQuery;
use DreamFactory\Core\Database\Components\TableDescriber;
use DreamFactory\Core\Database\Components\TableMutation;
use DreamFactory\Core\Database\Components\TableQuery;
use DreamFactory\Core\Database\Components\TableRecordMutation;
use DreamFactory\Core\Database\Components\TableRecordQuery;
use DreamFactory\Core\Database\Enums\DbFunctionUses;
use DreamFactory\Core\Database\Schema\RelationSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Enums\DbComparisonOperators;
use DreamFactory\Core\Enums\DbLogicalOperators;
use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\BatchException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\NotImplementedException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Database\Components\RelationTransactionContext;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\Session;
use GraphQL\Type\Definition\Type;
use ServiceManager;

abstract class BaseDbTableResource extends BaseDbResource
{
    use DataValidator, TableDescriber;

    //*************************************************************************
    //	Constants
    //*************************************************************************

    /**
     * Format a primary-key value for safe interpolation into an
     * ApiOptions::FILTER expression.
     *
     * Numeric values are returned unquoted. String values must match a strict
     * allowlist (alphanumeric, dash, underscore — covers integers, UUIDs,
     * slugs); any other character throws BadRequestException. The strict
     * allowlist forecloses the SQL-syntax bypass paths the relationship code
     * has historically been vulnerable to (single quote, comment, paren,
     * stacked statement) without requiring deep changes to the downstream
     * filter parser.
     *
     * @param  mixed $value  The PK value to embed.
     * @return string        Interpolation-safe representation: numeric raw,
     *                       string single-quoted.
     * @throws BadRequestException  When $value is non-scalar or contains
     *                              characters outside the allowlist.
     */
    public static function formatPkFilterValue($value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            throw new BadRequestException(
                'Relationship filter values must be scalar primary-key values.'
            );
        }
        // Allowlist: alphanumerics + a small set of identifier-ish characters
        // (dot, at, plus, hyphen, underscore) to support email-style PKs,
        // UUIDs, and slugs. Keeps quotes / parens / whitespace / SQL keywords
        // out — those are the actual injection enablers.
        if (preg_match('/^[A-Za-z0-9._@+\-]+$/', $value) !== 1) {
            throw new BadRequestException(
                'Relationship filter primary-key value contains forbidden characters.'
            );
        }
        return "'" . $value . "'";
    }

    /**
     * Resource tag for dealing with table schema
     */
    const RESOURCE_NAME = '_table';
    /**
     * Replacement tag for dealing with table schema events
     */
    const EVENT_IDENTIFIER = '{table_name}';
    /**
     * Default maximum records returned on filter request
     */
    const MAX_RECORDS_RETURNED = 1000;

    //*************************************************************************
    //	Members
    //*************************************************************************

    /**
     * @var boolean
     */
    protected $useBlendFormat = true;
    /**
     * @var TableSchema
     */
    protected $transactionTableSchema = null;
    /**
     * @var string
     */
    protected $transactionTable = null;
    /**
     * @var array
     */
    protected $tableFieldsInfo = [];
    /**
     * @var array
     */
    protected $tableIdsInfo = [];
    /**
     * @var array
     */
    protected $batchIds = [];
    /**
     * @var array
     */
    protected $batchRecords = [];
    /**
     * @var array
     */
    protected $rollbackRecords = [];

    //*************************************************************************
    //	Methods
    //*************************************************************************

    /**
     * {@inheritdoc}
     */
    public function getResourceName()
    {
        return static::RESOURCE_NAME;
    }

    /**
     * {@inheritdoc}
     */
    public function listResources($schema = null, $refresh = false)
    {
        $result = $this->parent->getTableNames($schema, $refresh);
        $resources = [];
        foreach ($result as $table) {
            $name = $table->getName(true);
            if (!empty($this->getPermissions($name))) {
                $resources[] = $name;
            }
        }

        return $resources;
    }

    /**
     * @param null $schema
     * @param bool $refresh
     *
     * @return array
     */
    public function listAccessComponents($schema = null, $refresh = false)
    {
        $output = [];
        $result = $this->listResources($schema, $refresh);
        foreach ($result as $name) {
            $output[] = $this->getResourceName() . '/' . $name . '/';
            $output[] = $this->getResourceName() . '/' . $name . '/*';
        }

        return $output;
    }

    /**
     * {@inheritdoc}
     */
    public function getResources()
    {
        $refresh = $this->request->getParameterAsBool(ApiOptions::REFRESH);
        $schema = $this->request->getParameter(ApiOptions::SCHEMA, '');
        $ids = static::validateAsArray($this->request->getParameter(ApiOptions::IDS), ',');
        $result = $this->parent->getTableNames($schema, $refresh);
        $resources = [];
        foreach ($result as $table) {
            $name = $table->getName(true);
            if ((false !== $ids) && !empty($ids)) {
                if (false === array_search($name, $ids)) {
                    continue;
                }
            }
            $access = $this->getPermissions($name);
            if (!empty($access)) {
                $info = $table->toArray(true);
                $info['access'] = VerbsMask::maskToArray($access);
                $resources[] = $info;
            }
        }

        return $resources;
    }

    /**
     * @param string $name       The name of the table to check
     * @param bool   $returnName If true, the table name is returned instead of TRUE
     *
     * @return bool
     * @throws \Exception
     */
    public function doesTableExist($name, $returnName = false)
    {
        if (empty($name)) {
            throw new \InvalidArgumentException('Table name cannot be empty.');
        }

        $result = $this->parent->getTableNames();
        // re-key by alias
        $tables = [];
        foreach ($result as $table) {
            $tables[strtolower($table->getName(true))] = $table;
        }
        //	Search normal, return real name
        $ndx = strtolower($name);
        if (isset($tables[$ndx])) {
            return $returnName ? $tables[$ndx]->name : true;
        }

        return false;
    }

    /**
     * {@InheritDoc}
     */
    protected function setResourceMembers($response_path = null)
    {
        $out = parent::setResourceMembers($response_path);

        $this->detectRequestMembers();

        return $out;
    }

    protected function getOptionalParameters()
    {
        return [
            ApiOptions::FIELDS,
            ApiOptions::IDS,
            ApiOptions::FILTER,
            ApiOptions::LIMIT,
            ApiOptions::OFFSET,
            ApiOptions::ORDER,
            ApiOptions::GROUP,
            ApiOptions::COUNT_ONLY,
            ApiOptions::PARAMS,
            ApiOptions::CONTINUES,
            ApiOptions::ROLLBACK
        ];
    }

    /**
     * {@InheritDoc}
     */
    protected function detectRequestMembers()
    {
        if (!empty($this->resource)) {
            $payload = $this->getPayloadData();
            $options = $this->request->getParameters();
            $optionNames = $this->getOptionalParameters();
            $updateOptions = false;

            // merge in possible payload options
            foreach ($optionNames as $key => $value) {
                if (!array_key_exists($value, $options)) {
                    if (is_array($payload) && array_key_exists($value, $payload)) {
                        $updateOptions = true;
                        $options[$value] = $payload[$value];
                    } elseif (!empty($otherNames = ApiOptions::getAliases($value))) {
                        foreach ($otherNames as $other) {
                            if (!array_key_exists($other, $options)) {
                                if (is_array($payload) && array_key_exists($other, $payload)) {
                                    $updateOptions = true;
                                    $options[$value] = $payload[$other];
                                }
                            } else {
                                $updateOptions = true;
                                $options[$value] = $options[$other];
                            }
                        }
                    }
                }
            }

            // set defaults if not present
            if (Verbs::GET == $this->request->getMethod()) {
                // default for GET should be "return all fields"
                if (!array_key_exists(ApiOptions::FIELDS, $options)) {
                    $updateOptions = true;
                    $options[ApiOptions::FIELDS] = ApiOptions::FIELDS_ALL;
                }
            }

            // Add server side filtering properties
            $resource = $this->name . '/' . $this->resource;
            if ($ssFilters = Session::getServiceFilters($this->getRequestedAction(), $this->parent->name, $resource,
                $this->request->getRequestorType())
            ) {
                $updateOptions = true;
                $options['ss_filters'] = $ssFilters;
            }

            if ($updateOptions) {
                $this->request->setParameters($options);
            }

            // All calls can request related data to be returned
            $related = $this->request->getParameter(ApiOptions::RELATED);
            if (!empty($related) && is_string($related) && (ApiOptions::FIELDS_ALL !== $related)) {
                if (!is_array($related)) {
                    $related = array_map('trim', explode(',', $related));
                }
                $relations = [];
                foreach ($related as $relative) {
                    // search for relation + '_' + option because '.' is replaced by '_'
                    $relations[strtolower($relative)] =
                        [
                            'name'             => $relative,
                            ApiOptions::FIELDS => $this->request->getParameter(
                                str_replace('.', '_', $relative . '.' . ApiOptions::FIELDS),
                                ApiOptions::FIELDS_ALL),
                            ApiOptions::LIMIT  => $this->request->getParameter(
                                str_replace('.', '_', $relative . '.' . ApiOptions::LIMIT),
                                $this->getMaxRecordsReturnedLimit()),
                            ApiOptions::ORDER  => $this->request->getParameter(
                                str_replace('.', '_', $relative . '.' . ApiOptions::ORDER)),
                            ApiOptions::GROUP  => $this->request->getParameter(
                                str_replace('.', '_', $relative . '.' . ApiOptions::GROUP)),
                        ];
                }

                $this->request->setParameter(ApiOptions::RELATED, $relations);
            }
        }

        return $this;
    }

    /**
     * @param string $table
     * @param string $action
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     */
    protected function validateTableAccess($table, $action = null)
    {
        if (empty($table)) {
            throw new BadRequestException('Table name can not be empty.');
        }

        $this->checkPermission($action, $table);
    }

    protected function getEventName()
    {
        $suffix = '';
        switch (count($this->resourceArray)) {
            case 1:
                $suffix = '.' . static::EVENT_IDENTIFIER;
                break;
            case 2:
                $suffix = '.' . static::EVENT_IDENTIFIER . '.{id}';
                break;
            default:
                break;
        }

        return parent::getEventName() . $suffix;
    }


    protected function firePreProcessEvent($name = null, $resource = null)
    {
        // fire default first
        // Try the generic table event
        parent::firePreProcessEvent($name, $resource);

        // also fire more specific event
        // Try the actual table name event
        switch (count($this->resourceArray)) {
            case 1:
                parent::firePreProcessEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $resource);
                break;
            case 2:
                parent::firePreProcessEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $this->resourceArray[1]);
                break;
        }
    }

    protected function firePostProcessEvent($name = null, $resource = null)
    {
        // fire default first
        // Try the generic table event
        parent::firePostProcessEvent($name, $resource);

        // also fire more specific event
        // Try the actual table name event
        switch (count($this->resourceArray)) {
            case 1:
                parent::firePostProcessEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $resource);
                break;
            case 2:
                parent::firePostProcessEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $this->resourceArray[1]);
                break;
        }
    }

    protected function fireFinalEvent($name = null, $resource = null)
    {
        // fire default first
        // Try the generic table event
        parent::fireFinalEvent($name, $resource);

        // also fire more specific event
        // Try the actual table name event
        switch (count($this->resourceArray)) {
            case 1:
                parent::fireFinalEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $resource);
                break;
            case 2:
                parent::fireFinalEvent(str_replace(static::EVENT_IDENTIFIER, $this->resourceArray[0],
                    $this->getEventName()), $this->resourceArray[1]);
                break;
        }
    }

    /** The class that takes request statistics notes (replaceable in tests). */
    protected static string $statisticsNotes = StatContext::class;

    /**
     * Notes, for request statistics, that the running service call was answered from the record cache.
     * Does nothing when the installed df-core has no request statistics (or no such note), and never throws.
     */
    protected static function noteCacheHit()
    {
        try {
            $class = self::$statisticsNotes;
            if (class_exists($class) && method_exists($class, 'cacheHit')) {
                $class::cacheHit();
            }
        } catch (\Throwable $e) {
            // statistics never change the response
        }
    }

    /**
     * The key under which the answer to this GET request is kept in the record cache: the name of the table and a
     * digest of the id, the request options and the resolved values. The digest gives all keys the same length, as
     * some cache stores limit it. Requests with the same options and the same values share an entry.
     *
     * @param string $tableName
     * @param array  $options
     *
     * @return string
     * @throws \Exception
     */
    protected function getRecordCacheKey($tableName, array $options)
    {
        // the cache buster has no effect on the answer, and a refresh renews the entry of the request
        unset($options['_'], $options[ApiOptions::REFRESH]);
        $options += [ApiOptions::FIELDS => ApiOptions::FIELDS_ALL];
        ksort($options, SORT_STRING); // the order of the options does not matter

        $parts = [$tableName, $this->resourceId, $options, $this->getRecordCacheValues($tableName, $options)];

        return mb_strcut($tableName, 0, 64, 'UTF-8') . ':' .
            hash_hmac('sha256', serialize($parts), (string)config('app.key'));
    }

    /**
     * Resolved values that are part of the cache key.
     *
     * @param string $tableName
     * @param array  $options
     *
     * @return array
     * @throws \Exception
     */
    protected function getRecordCacheValues($tableName, array $options)
    {
        $values = [];

        // request options with lookups resolved
        $written = ['id' => $this->resourceId, 'options' => $options];
        $resolved = $written;
        Session::replaceLookups($resolved);
        if ($resolved !== $written) {
            $values['request'] = $resolved;
        }

        // service settings with lookups resolved
        if (!empty($settings = $this->parent->getSettingsCacheKey())) {
            $values['settings'] = $settings;
        }

        // role configuration, for requests with related records
        if (!Session::isSysAdmin() && $this->readsRelatedRecords($tableName, $options)) {
            $values['access'] = $this->getRoleReadAccess();
        }

        return $values;
    }

    /**
     * Whether a GET request returns related records, because it asks for them or because a relationship of the table
     * is always fetched.
     *
     * @param string $tableName
     * @param array  $options
     *
     * @return bool
     * @throws \Exception
     */
    protected function readsRelatedRecords($tableName, array $options)
    {
        foreach ($options as $name => $value) {
            if (!empty($value) && (0 === strcasecmp($name, ApiOptions::RELATED))) {
                return true;
            }
        }
        $schema = $this->parent->getTableSchema($tableName);

        return $schema && !empty($schema->fetchRequiresRelations);
    }

    /**
     * Role configuration that is part of the cache key, with lookups resolved.
     *
     * @return array
     */
    protected function getRoleReadAccess()
    {
        $access = [];
        foreach ((array)Session::get('role.services') as $line) {
            $reads = (bool)((int)array_get($line, 'verb_mask') & VerbsMask::GET_MASK);
            $filters = $reads ? (array)array_get($line, 'filters') : [];
            Session::replaceLookups($filters);
            $access[] = [
                array_get($line, 'service'),
                array_get($line, 'component'),
                array_get($line, 'requestor_mask'),
                $reads,
                $filters,
                empty($filters) ? null : array_get($line, 'filter_op'),
            ];
        }

        return $access;
    }

    /**
     * @return array|int
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     * @throws \DreamFactory\Core\Exceptions\RestException
     * @throws \Exception
     */
    protected function handleGET()
    {
        if (empty($this->resource)) {
            return parent::handleGET();
        }

        if (false === ($tableName = $this->doesTableExist($this->resource, true))) {
            throw new NotFoundException('Table "' . $this->resource . '" does not exist in the database.');
        }

        $options = (array)$this->request->getParameters();
        $refresh = array_get_bool($options, ApiOptions::REFRESH);
        $cacheKey = '';
        if (!array_key_exists(ApiOptions::FIELDS, $options)) {
            $options[ApiOptions::FIELDS] = ApiOptions::FIELDS_ALL;
        }

        if (!is_null($this->resourceId)) {
            if ($this->parent->getCacheEnabled()) {
                $cacheKey = $this->getRecordCacheKey($tableName, $options);
                if (!$refresh && (null !== $result = $this->parent->getFromCache($cacheKey))) {
                    static::noteCacheHit();

                    return $result;
                }
            }
            //	Single resource by ID
            $result = $this->retrieveRecordById($tableName, $this->resourceId, $options);

            if (!empty($cacheKey)) {
                $this->parent->addToCache($cacheKey, $result);
            }

            return $result;
        }

        $ids = array_get($options, ApiOptions::IDS);
        if (!is_null($ids)) {
            if ($this->parent->getCacheEnabled()) {
                $cacheKey = $this->getRecordCacheKey($tableName, $options);
                if (!$refresh && (null !== $result = $this->parent->getFromCache($cacheKey))) {
                    static::noteCacheHit();

                    return $result;
                }
            }
            //	Multiple resources by ID
            $result = $this->retrieveRecordsByIds($tableName, $ids, $options);
        } elseif (!empty($records = ResourcesWrapper::unwrapResources($this->getPayloadData()))) {
            // passing records to have them updated with new or more values, id field required
            $result = $this->retrieveRecords($tableName, $records, $options);
        } else {
            if ($this->parent->getCacheEnabled()) {
                $cacheKey = $this->getRecordCacheKey($tableName, $options);
                if (!$refresh && (null !== $result = $this->parent->getFromCache($cacheKey))) {
                    static::noteCacheHit();

                    return $result;
                }
            }

            $filter = array_get($options, ApiOptions::FILTER);
            $params = (array)array_get($options, ApiOptions::PARAMS, []);

            $result = $this->retrieveRecordsByFilter($tableName, $filter, $params, $options);
        }

        if (is_array($result)) {
            $meta = array_get($result, 'meta');
            unset($result['meta']);

            $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
            $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
            $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL,
                !empty($meta));

            if (!empty($meta)) {
                $result['meta'] = $meta;
            }
        }

        if (!empty($cacheKey)) {
            $this->parent->addToCache($cacheKey, $result);
        }

        return $result;
    }

    /**
     * @return bool|array
     * @throws BadRequestException
     * @throws NotFoundException
     * @throws \Exception
     */
    protected function handlePOST()
    {
        if (empty($this->resource)) {
            // not currently supported, maybe batch opportunity?
            return false;
        }

        if (false === ($tableName = $this->doesTableExist($this->resource, true))) {
            throw new NotFoundException('Table "' . $this->resource . '" does not exist in the database.');
        }

        if (!is_null($this->resourceId)) {
            throw new BadRequestException('Create record by identifier not currently supported.');
        }

        $records = ResourcesWrapper::unwrapResources($this->getPayloadData());
        if (empty($records)) {
            throw new BadRequestException('No record(s) detected in request.' . ResourcesWrapper::getWrapperMsg());
        }

        $options = $this->request->getParameters();
        $result = $this->createRecords($tableName, $records, $options);

        $meta = array_get($result, 'meta');
        unset($result['meta']);

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        if (!empty($meta)) {
            $result['meta'] = $meta;
        }

        return $result;
    }

    /**
     * @return bool|array
     * @throws BadRequestException
     * @throws InternalServerErrorException
     * @throws NotFoundException
     * @throws RestException
     * @throws \Exception
     */
    protected function handlePUT()
    {
        if (empty($this->resource)) {
            // not currently supported, maybe batch opportunity?
            return false;
        }

        if (false === ($tableName = $this->doesTableExist($this->resource, true))) {
            throw new NotFoundException('Table "' . $this->resource . '" does not exist in the database.');
        }

        $options = $this->request->getParameters();

        if (!is_null($this->resourceId)) {
            return $this->updateRecordById($tableName, $this->getPayloadData(), $this->resourceId, $options);
        }

        $records = ResourcesWrapper::unwrapResources($this->getPayloadData());
        if (empty($records)) {
            throw new BadRequestException('No record(s) detected in request.' . ResourcesWrapper::getWrapperMsg());
        }

        $ids = array_get($options, ApiOptions::IDS);
        if (!is_null($ids) && ('' !== $ids)) {
            $record = array_get($records, 0, $records);
            $result = $this->updateRecordsByIds($tableName, $record, $ids, $options);
        } else {
            $filter = array_get($options, ApiOptions::FILTER);
            if (!empty($filter)) {
                $record = array_get($records, 0, $records);
                $params = array_get($options, ApiOptions::PARAMS, []);
                $result = $this->updateRecordsByFilter(
                    $tableName,
                    $record,
                    $filter,
                    $params,
                    $options
                );
            } else {
                $result = $this->updateRecords($tableName, $records, $options);
            }
        }

        $meta = array_get($result, 'meta');
        unset($result['meta']);

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        if (!empty($meta)) {
            $result['meta'] = $meta;
        }

        return $result;
    }

    /**
     * @return bool|array
     * @throws BadRequestException
     * @throws NotFoundException
     * @throws \Exception
     */
    protected function handlePATCH()
    {
        if (empty($this->resource)) {
            // not currently supported, maybe batch opportunity?
            return false;
        }

        if (false === ($tableName = $this->doesTableExist($this->resource, true))) {
            throw new NotFoundException('Table "' . $this->resource . '" does not exist in the database.');
        }

        $options = $this->request->getParameters();

        if (!is_null($this->resourceId)) {
            return $this->patchRecordById($tableName, $this->getPayloadData(), $this->resourceId, $options);
        }

        $records = ResourcesWrapper::unwrapResources($this->getPayloadData());
        if (empty($records)) {
            throw new BadRequestException('No record(s) detected in request.' . ResourcesWrapper::getWrapperMsg());
        }

        $ids = array_get($options, ApiOptions::IDS);
        if (!is_null($ids) && ('' !== $ids)) {
            $record = array_get($records, 0, $records);
            $result = $this->patchRecordsByIds($tableName, $record, $ids, $options);
        } else {
            $filter = array_get($options, ApiOptions::FILTER);
            if (!empty($filter)) {
                $record = array_get($records, 0, $records);
                $params = array_get($options, ApiOptions::PARAMS, []);
                $result = $this->patchRecordsByFilter(
                    $tableName,
                    $record,
                    $filter,
                    $params,
                    $options
                );
            } else {
                $result = $this->patchRecords($tableName, $records, $options);
            }
        }

        $meta = array_get($result, 'meta');
        unset($result['meta']);

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        if (!empty($meta)) {
            $result['meta'] = $meta;
        }

        return $result;
    }

    /**
     * @return bool|array
     * @throws BadRequestException
     * @throws NotFoundException
     * @throws \Exception
     */
    protected function handleDELETE()
    {
        if (empty($this->resource)) {
            // not currently supported, maybe batch opportunity?
            return false;
        }

        if (false === ($tableName = $this->doesTableExist($this->resource, true))) {
            throw new NotFoundException('Table "' . $this->resource . '" does not exist in the database.');
        }

        $options = $this->request->getParameters();

        if (!is_null($this->resourceId)) {
            return $this->deleteRecordById($tableName, $this->resourceId, $options);
        }

        $ids = array_get($options, ApiOptions::IDS);
        if (!is_null($ids) && ('' !== $ids)) {
            $result = $this->deleteRecordsByIds($tableName, $ids, $options);
        } else {
            $records = ResourcesWrapper::unwrapResources($this->getPayloadData());
            if (!empty($records)) {
                $result = $this->deleteRecords($tableName, $records, $options);
            } else {
                $filter = array_get($options, ApiOptions::FILTER);
                if (!empty($filter)) {
                    $params = array_get($options, ApiOptions::PARAMS, []);
                    $result = $this->deleteRecordsByFilter($tableName, $filter, $params, $options);
                } else {
                    if (!array_get_bool($options, ApiOptions::FORCE)) {
                        throw new BadRequestException('No filter or records given for delete request.');
                    }

                    return $this->truncateTable($tableName, $options);
                }
            }
        }

        $meta = array_get($result, 'meta');
        unset($result['meta']);

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        if (!empty($meta)) {
            $result['meta'] = $meta;
        }

        return $result;
    }

    // Handle table record operations

    /**
     * @param string $table
     * @param array  $records
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function createRecords($table, $records, $extras = [])
    {
        $records = static::validateAsArray($records, null, true, 'The request contains no valid record sets.');

        $isSingle = (1 == count($records));
        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK, false);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES, false);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes, false);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        $out = [];
        $errors = false;
        foreach ($records as $index => $record) {
            try {
                if (false === $id = $this->checkForIds($record, $this->tableIdsInfo, $extras, true)) {
                    throw new BadRequestException("Required id field(s) not found in record $index: " .
                        print_r($record, true));
                }

                $out[$index] = $this->addToTransaction($record, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be created.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        if ($result = $this->commitTransaction($extras)) {
            // operation performed, take output, override earlier
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param array  $record
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function createRecord($table, $record, $extras = [])
    {
        $records = static::validateAsArray($record, null, true, 'The request contains no valid record fields.');

        try {
            $results = $this->createRecords($table, $records, $extras);

            return $results[0];
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to create records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param array  $records
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function updateRecords($table, $records, $extras = [])
    {
        $records = static::validateAsArray($records, null, true, 'The request contains no valid record sets.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($records));
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK, false);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES, false);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        $out = [];
        $errors = false;
        foreach ($records as $index => $record) {
            try {
                if (false === $id = $this->checkForIds($record, $this->tableIdsInfo, $extras)) {
                    throw new BadRequestException("Required id field(s) not found in record $index: " .
                        print_r($record, true));
                }

                $out[$index] = $this->addToTransaction($record, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                // mark error and index for batch results
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be updated.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        if ($result = $this->commitTransaction($extras)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param array  $record
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function updateRecord($table, $record, $extras = [])
    {
        $records = static::validateAsArray($record, null, true, 'The request contains no valid record fields.');

        try {
            $results = $this->updateRecords($table, $records, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to update records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param array  $record
     * @param mixed  $filter
     * @param array  $params
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function updateRecordsByFilter($table, $record, $filter = null, $params = [], $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'There are no fields in the record.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);

        // slow, but workable for now, maybe faster than merging individuals
        $extras[ApiOptions::FIELDS] = '';
        $records = $this->retrieveRecordsByFilter($table, $filter, $params, $extras);
        unset($records['meta']);

        $fieldsInfo = $this->getFieldsInfo($table);
        $idsInfo = $this->getIdsInfo($table, $fieldsInfo, $idFields, $idTypes);
        if (empty($idsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        $ids = $this->recordsAsIds($records, $idsInfo);
        if (empty($ids)) {
            return [];
        }

        $extras[ApiOptions::FIELDS] = $fields;

        return $this->updateRecordsByIds($table, $record, $ids, $extras);
    }

    /**
     * @param string $table
     * @param array  $record
     * @param mixed  $ids - array or comma-delimited list of record identifiers
     * @param array  $extras
     *
     * @throws InternalServerErrorException
     * @throws BadRequestException
     * @throws RestException
     * @return array
     */
    public function updateRecordsByIds($table, $record, $ids, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'There are no fields in the record.');
        $ids = static::validateAsArray($ids, ',', true, 'The request contains no valid identifiers.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($ids));
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        static::removeIds($record, $idFields);
        $extras['updates'] = $record;

        $out = [];
        $errors = false;
        foreach ($ids as $index => $id) {
            try {
                if (false === $id = $this->checkForIds($id, $this->tableIdsInfo, $extras, true)) {
                    throw new BadRequestException("Required id field(s) not valid in request $index: " .
                        print_r($id, true));
                }

                $out[$index] = $this->addToTransaction(null, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                // mark error and index for batch results
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be updated.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        $result = $this->commitTransaction($extras);
        if (isset($result)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param array  $record
     * @param string $id
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function updateRecordById($table, $record, $id, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'The request contains no valid record fields.');

        try {
            $results = $this->updateRecordsByIds($table, $record, $id, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to update records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param array  $records
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function patchRecords($table, $records, $extras = [])
    {
        $records = static::validateAsArray($records, null, true, 'The request contains no valid record sets.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($records));
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        $out = [];
        $errors = false;
        foreach ($records as $index => $record) {
            try {
                if (false === $id = $this->checkForIds($record, $this->tableIdsInfo, $extras)) {
                    throw new BadRequestException("Required id field(s) not found in record $index: " .
                        print_r($record, true));
                }

                $out[$index] = $this->addToTransaction($record, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                // mark error and index for batch results
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be updated.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        $result = $this->commitTransaction($extras);
        if (isset($result)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param array  $record
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function patchRecord($table, $record, $extras = [])
    {
        $records = static::validateAsArray($record, null, true, 'The request contains no valid record fields.');

        try {
            $results = $this->patchRecords($table, $records, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to patch records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param  array $record
     * @param mixed  $filter
     * @param array  $params
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function patchRecordsByFilter($table, $record, $filter = null, $params = [], $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'There are no fields in the record.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);

        // slow, but workable for now, maybe faster than merging individuals
        $extras[ApiOptions::FIELDS] = '';
        $records = $this->retrieveRecordsByFilter($table, $filter, $params, $extras);
        unset($records['meta']);

        $fieldsInfo = $this->getFieldsInfo($table);
        $idsInfo = $this->getIdsInfo($table, $fieldsInfo, $idFields, $idTypes);
        if (empty($idsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        $ids = $this->recordsAsIds($records, $idsInfo);
        if (empty($ids)) {
            return [];
        }

        $extras[ApiOptions::FIELDS] = $fields;

        return $this->patchRecordsByIds($table, $record, $ids, $extras);
    }

    /**
     * @param string $table
     * @param array  $record
     * @param mixed  $ids - array or comma-delimited list of record identifiers
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function patchRecordsByIds($table, $record, $ids, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'There are no fields in the record.');
        $ids = static::validateAsArray($ids, ',', true, 'The request contains no valid identifiers.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($ids));
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        static::removeIds($record, $idFields);
        $extras['updates'] = $record;

        $out = [];
        $errors = false;
        foreach ($ids as $index => $id) {
            try {
                if (false === $id = $this->checkForIds($id, $this->tableIdsInfo, $extras, true)) {
                    throw new BadRequestException("Required id field(s) not valid in request $index: " .
                        print_r($id, true));
                }

                $out[$index] = $this->addToTransaction(null, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                // mark error and index for batch results
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be updated.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        if ($result = $this->commitTransaction($extras)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param array  $record
     * @param string $id
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function patchRecordById($table, $record, $id, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'The request contains no valid record fields.');

        try {
            $results = $this->patchRecordsByIds($table, $record, $id, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to patch records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param array  $records
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function deleteRecords($table, $records, $extras = [])
    {
        $records = static::validateAsArray($records, null, true, 'The request contains no valid record sets.');

        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $fieldsInfo = $this->getFieldsInfo($table);
        $idsInfo = $this->getIdsInfo($table, $fieldsInfo, $idFields, $idTypes);
        if (empty($idsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        $ids = [];
        foreach ($records as $record) {
            $ids[] = $this->checkForIds($record, $idsInfo, $extras);
        }

        return $this->deleteRecordsByIds($table, $ids, $extras);
    }

    /**
     * @param string $table
     * @param array  $record
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function deleteRecord($table, $record, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'The request contains no valid record fields.');

        try {
            $results = $this->deleteRecords($table, [$record], $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to delete records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param mixed  $filter
     * @param array  $params
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function deleteRecordsByFilter($table, $filter, $params = [], $extras = [])
    {
        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);

        // slow, but workable for now, maybe faster than deleting individuals
        $extras[ApiOptions::FIELDS] = '';
        $records = $this->retrieveRecordsByFilter($table, $filter, $params, $extras);
        unset($records['meta']);

        $fieldsInfo = $this->getFieldsInfo($table);
        $idsInfo = $this->getIdsInfo($table, $fieldsInfo, $idFields, $idTypes);
        if (empty($idsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        $ids = $this->recordsAsIds($records, $idsInfo, $extras);
        if (empty($ids)) {
            return [];
        }

        $extras[ApiOptions::FIELDS] = $fields;

        return $this->deleteRecordsByIds($table, $ids, $extras);
    }

    /**
     * @param string $table
     * @param mixed  $ids - array or comma-delimited list of record identifiers
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function deleteRecordsByIds($table, $ids, $extras = [])
    {
        $ids = static::validateAsArray($ids, ',', true, 'The request contains no valid identifiers.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($ids));
        $rollback = array_get_bool($extras, ApiOptions::ROLLBACK);
        $continue = array_get_bool($extras, ApiOptions::CONTINUES);
        if ($rollback && $continue) {
            throw new BadRequestException('Rollback and continue operations can not be requested at the same time.');
        }

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        $out = [];
        $errors = false;
        foreach ($ids as $index => $id) {
            try {
                if (false === $id = $this->checkForIds($id, $this->tableIdsInfo, $extras, true)) {
                    throw new BadRequestException("Required id field(s) not valid in request $index: " .
                        print_r($id, true));
                }

                $out[$index] = $this->addToTransaction(null, $id, $extras, $rollback, $continue, $isSingle);
            } catch (\Exception $ex) {
                $errors = true;
                $out[$index] = $ex;
                if ($rollback || !$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            $msg = 'Batch Error: Not all requested records could be deleted.';

            if ($rollback) {
                $this->rollbackTransaction();
                $msg .= " All changes rolled back.";
            }

            throw new BatchException($out, $msg);
        }

        $result = $this->commitTransaction($extras);
        if (isset($result)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param string $id
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function deleteRecordById($table, $id, $extras = [])
    {
        try {
            $results = $this->deleteRecordsByIds($table, $id, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to delete records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * Delete all table entries but keep the table
     *
     * @param string $table
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function truncateTable($table, $extras = [])
    {
        // todo faster way?
        $records = $this->retrieveRecordsByFilter($table, null, null, $extras);

        if (!empty($records)) {
            $this->deleteRecords($table, $records, $extras);
        }

        return ['success' => true];
    }

    /**
     * @param string $table
     * @param mixed  $filter
     * @param array  $params
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    abstract public function retrieveRecordsByFilter($table, $filter = null, $params = [], $extras = []);

    /**
     * @param string $table
     * @param array  $records
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function retrieveRecords($table, $records, $extras = [])
    {
        $records = static::validateAsArray($records, null, true, 'The request contains no valid record sets.');

        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);

        $fieldsInfo = $this->getFieldsInfo($table);
        $idsInfo = $this->getIdsInfo($table, $fieldsInfo, $idFields, $idTypes);
        if (empty($idsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        $ids = [];
        foreach ($records as $record) {
            $ids[] = $this->checkForIds($record, $idsInfo, $extras);
        }

        return $this->retrieveRecordsByIds($table, $ids, $extras);
    }

    /**
     * @param string $table
     * @param array  $record
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function retrieveRecord($table, $record, $extras = [])
    {
        $record = static::validateAsArray($record, null, false, 'The request contains no valid record fields.');

        try {
            $results = $this->retrieveRecords($table, [$record], $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to retrieve records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table
     * @param mixed  $ids - array or comma-delimited list of record identifiers
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function retrieveRecordsByIds($table, $ids, $extras = [])
    {
        $ids = static::validateAsArray($ids, ',', true, 'The request contains no valid identifiers.');

        $fields = array_get($extras, ApiOptions::FIELDS);
        $idFields = array_get($extras, ApiOptions::ID_FIELD);
        $idTypes = array_get($extras, ApiOptions::ID_TYPE);
        $isSingle = (1 == count($ids));
        $continue = array_get_bool($extras, ApiOptions::CONTINUES);

        $this->initTransaction($table, $idFields, $idTypes);

        $extras['id_fields'] = $idFields;
        $extras['require_more'] = static::requireMoreFields($fields, $idFields);

        $out = [];
        $errors = false;
        foreach ($ids as $index => $id) {
            try {
                if (false === $id = $this->checkForIds($id, $this->tableIdsInfo, $extras, true)) {
                    throw new BadRequestException("Required id field(s) not valid in request $index: " .
                        print_r($id, true));
                }

                $out[$index] = $this->addToTransaction(null, $id, $extras, false, $continue, $isSingle);
            } catch (\Exception $ex) {
                // mark error and index for batch results
                $errors = true;
                $out[$index] = $ex;
                if (!$continue) {
                    break;
                }
            }
        }

        if ($errors) {
            throw new BatchException($out, 'Batch Error: Not all requested records could be retrieved.');
        }

        if ($result = $this->commitTransaction($extras)) {
            $out = $result;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param mixed  $id
     * @param array  $extras
     *
     * @throws \Exception
     * @return array
     */
    public function retrieveRecordById($table, $id, $extras = [])
    {
        try {
            $results = $this->retrieveRecordsByIds($table, $id, $extras);

            return array_get($results, 0, []);
        } catch (BatchException $ex) {
            $response = $ex->pickResponse(0);
            if ($response instanceof \Exception) {
                throw $response;
            }

            return $response;
        } catch (RestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to retrieve records from '$table'.\n" . $ex->getMessage());
        }
    }

    /**
     * @param string $table_name
     * @param        $id_fields
     * @param        $id_types
     * @param bool   $require_ids
     *
     * @return bool
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \DreamFactory\Core\Exceptions\InternalServerErrorException
     */
    protected function initTransaction($table_name, &$id_fields = null, $id_types = null, $require_ids = true)
    {
        $this->transactionTable = $table_name;
        $this->transactionTableSchema = $this->getTableSchema(null, $table_name);
        $this->tableFieldsInfo = $this->getFieldsInfo($table_name);
        $this->tableIdsInfo = $this->getIdsInfo($table_name, $this->tableFieldsInfo, $id_fields, $id_types);
        $this->batchRecords = [];
        $this->batchIds = [];
        $this->rollbackRecords = [];

        if ($require_ids && empty($this->tableIdsInfo)) {
            throw new InternalServerErrorException("Identifying field(s) could not be determined.");
        }

        return true;
    }

    /**
     * @param mixed      $record
     * @param mixed      $id
     * @param null|array $extras Additional items needed to complete the transaction
     * @param bool       $rollback
     * @param bool       $continue
     * @param bool       $single
     *
     * @return null|array Array of output fields
     */
    protected function addToTransaction(
        $record = null,
        $id = null,
        /** @noinspection PhpUnusedParameterInspection */
        $extras = null,
        /** @noinspection PhpUnusedParameterInspection */
        $rollback = false,
        /** @noinspection PhpUnusedParameterInspection */
        $continue = false,
        /** @noinspection PhpUnusedParameterInspection */
        $single = false
    ) {
        if (!empty($record)) {
            $this->batchRecords[] = $record;
        }
        if (!is_null($id)) {
            $this->batchIds[] = $id;
        }

        return null;
    }

    /**
     * @param null|array $extras Additional items needed to complete the transaction
     *
     * @throws NotFoundException
     * @throws BadRequestException
     * @return array Array of output records
     */
    abstract protected function commitTransaction($extras = null);

    /**
     * @param mixed $record
     *
     * @return bool
     */
    protected function addToRollback($record)
    {
        if (!empty($record)) {
            $this->rollbackRecords[] = $record;
        }

        return true;
    }

    /**
     * @return bool
     */
    abstract protected function rollbackTransaction();

    // Related records helpers

    /**
     * @param array            $record Record containing relationships by name if any
     * @param RelationSchema[] $relations
     *
     * @return void
     * @throws BadRequestException
     */
    protected function updatePreRelations(&$record, $relations, $context = null)
    {
        $record = array_change_key_case($record, CASE_LOWER);
        foreach ($relations as $name => $relationInfo) {
            if (!empty($relatedRecords = array_get($record, $name))) {
                switch ($relationInfo->type) {
                    case RelationSchema::BELONGS_TO:
                        try {
                            $this->updateBelongsTo($relationInfo, $record, $relatedRecords, $context);
                            unset($record[$name]);
                        } catch (\Exception $ex) {
                            if ($context && $context->shouldContinue()) {
                                $context->addError($name, $ex);
                                unset($record[$name]);
                            } else {
                                throw $ex;
                            }
                        }
                        break;
                }
            }
        }
    }

    /**
     * @param string           $table
     * @param array            $record Record containing relationships by name if any
     * @param RelationSchema[] $relations
     * @param bool             $allow_delete
     *
     * @return void
     * @throws BadRequestException
     * @throws InternalServerErrorException
     */
    protected function updatePostRelations($table, $record, $relations, $allow_delete = false, $context = null)
    {
        $schema = $this->getTableSchema(null, $table);
        $record = array_change_key_case($record, CASE_LOWER);
        foreach ($relations as $name => $relationInfo) {
            if (array_key_exists($name, $record)) {
                $relatedRecords = $record[$name];
                unset($record[$name]);
                try {
                    switch ($relationInfo->type) {
                        case RelationSchema::HAS_ONE:
                            $this->assignOneToOne(
                                $schema,
                                $record,
                                $relationInfo,
                                $relatedRecords,
                                $allow_delete,
                                $context
                            );
                            break;
                        case RelationSchema::HAS_MANY:
                            $this->assignManyToOne(
                                $schema,
                                $record,
                                $relationInfo,
                                $relatedRecords,
                                $allow_delete,
                                $context
                            );
                            break;
                        case RelationSchema::MANY_MANY:
                            $this->assignManyToOneByJunction(
                                $schema,
                                $record,
                                $relationInfo,
                                $relatedRecords,
                                $context
                            );
                            break;
                    }
                } catch (\Exception $ex) {
                    if ($context && $context->shouldContinue()) {
                        $context->addError($name, $ex);
                    } else {
                        throw $ex;
                    }
                }
            }
        }
    }

    /**
     * @param TableSchema      $schema
     * @param RelationSchema[] $relations
     * @param string|array     $requests
     * @param array            $data
     * @param boolean          $refresh
     *
     * @return void
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws InternalServerErrorException
     * @throws RestException
     */
    protected function retrieveRelatedRecords(TableSchema $schema, $relations, $requests, &$data, $refresh = false)
    {
        $relatedExtras = [
            ApiOptions::LIMIT   => $this->getMaxRecordsReturnedLimit(),
            ApiOptions::FIELDS  => ApiOptions::FIELDS_ALL,
            ApiOptions::REFRESH => $refresh
        ];
        foreach ($relations as $key => $relation) {
            if (empty($relation)) {
                throw new BadRequestException("Empty relationship found.");
            }

            if (is_array($requests) && array_key_exists($key, $requests)) {
                $requests[$key][ApiOptions::REFRESH] = $refresh;
                $this->retrieveRelationRecords($schema, $relation, $data, $requests[$key]);
            } elseif ((ApiOptions::FIELDS_ALL == $requests) || $relation->alwaysFetch) {
                $this->retrieveRelationRecords($schema, $relation, $data, $relatedExtras);
            }
        }
    }

    /**
     * @param string $serviceName
     * @param string $resource
     * @param null   $params
     *
     * @return mixed|null
     * @throws InternalServerErrorException
     * @throws RestException
     * @throws \Exception
     */
    protected function retrieveVirtualRecords($serviceName, $resource, $params = null)
    {
        if (empty($serviceName)) {
            return null;
        }

        $params = (is_array($params) ? $params : []);
        $request = new Service2ServiceRequest(Verbs::GET, $params);

        //  Now set the request object and go...
        $response = ServiceManager::handleServiceRequest($request, $serviceName, $resource);
        $content = $response->getContent();
        $status = $response->getStatusCode();

        if (empty($content)) {
            // No content specified.
            return null;
        }

        switch ($status) {
            case 200:
                if (isset($content)) {
                    return (isset($content['resource']) ? $content['resource'] : $content);
                }

                throw new InternalServerErrorException('Virtual query succeeded but returned invalid format.');
                break;
            default:
                if (isset($content, $content['error'])) {
                    $error = $content['error'];
                    extract($error);
                    /** @noinspection PhpUndefinedVariableInspection */
                    throw new RestException($status, $message, $code);
                }

                throw new RestException($status, 'Virtual query failed but returned invalid format.');
        }
    }

    /**
     * @param string     $serviceName
     * @param string     $resource
     * @param string     $verb
     * @param null|array $records
     * @param null|array $params
     *
     * @return mixed|null
     * @throws InternalServerErrorException
     * @throws NotImplementedException
     * @throws RestException
     * @throws \Exception
     */
    protected function handleVirtualRecords($serviceName, $resource, $verb, $records = null, $params = null, $context = null)
    {
        if (empty($serviceName)) {
            return null;
        }

        $result = null;
        $params = (is_array($params) ? $params : []);

        // Propagate transaction semantics to the target service
        if ($context) {
            if ($context->shouldRollback()) {
                $params[ApiOptions::ROLLBACK] = true;
            }
            if ($context->shouldContinue()) {
                $params[ApiOptions::CONTINUES] = true;
            }
        }

        $request = new Service2ServiceRequest($verb, $params);
        if (!empty($records)) {
            $records = ResourcesWrapper::wrapResources($records);
            $request->setContent($records);
        }

        //  Now set the request object and go...
        $response = ServiceManager::handleServiceRequest($request, $serviceName, $resource);
        $content = $response->getContent();
        $status = $response->getStatusCode();

        if (empty($content)) {
            // No content specified.
            return null;
        }

        switch ($status) {
            case 200:
            case 201:
                if (isset($content)) {
                    return (isset($content['resource']) ? $content['resource'] : $content);
                }

                throw new InternalServerErrorException('Virtual query succeeded but returned invalid format.');
                break;
            default:
                if (isset($content, $content['error'])) {
                    $error = $content['error'];
                    extract($error);
                    /** @noinspection PhpUndefinedVariableInspection */
                    throw new RestException($status, $message, $code);
                }

                throw new RestException($status, 'Virtual query failed but returned invalid format.');
        }
    }

    protected function getTableSchema($service, $table)
    {
        if (!empty($service) && ($service !== $this->getServiceName())) {
            // non-native service relation, go get it
            if (!empty($result = $this->retrieveVirtualRecords($service, '_schema/' . $table))) {
                return new TableSchema($result);
            }
        } else {
            return $this->parent->getTableSchema($table);
        }

        return null;
    }

    /**
     * @param string $service
     * @param string $table
     * @param array  $fields
     *
     */
    protected function replaceWithAliases($service, &$table, array &$fields)
    {
        if (!empty($refSchema = $this->getTableSchema($service, $table))) {
            $table = $refSchema->getName(true);
            foreach ($fields as &$field) {
                if (!empty($temp = $refSchema->getColumn($field))) {
                    $field = $temp->getName(true);
                }
            }
        }
    }

    /**
     * @param TableSchema    $schema
     * @param RelationSchema $relation
     * @param array          $data
     * @param array          $extras
     *
     * @return void
     * @throws InternalServerErrorException
     * @throws RestException
     * @throws \Exception
     */
    protected function retrieveRelationRecords(TableSchema $schema, RelationSchema $relation, &$data, $extras)
    {
        $relationName = $relation->getName(true);
        if (1 < count($relation->field)) {
            // todo How to handle multiple column foreign keys?
            throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
        }
        $relField = current($relation->field);
        $localFieldInfo = $schema->getColumn($relField);
        $localField = $localFieldInfo->getName(true);
        $extras = (is_array($extras) ? $extras : []);

        $fieldValues = [];
        foreach ($data as $ndx => $record) {
            switch ($relation->type) {
                case RelationSchema::BELONGS_TO:
                    $data[$ndx][$relationName] = null;
                    break;
                default:
                    $data[$ndx][$relationName] = [];
                    break;
            }
            $fieldValues[$ndx] = array_get($record, $localField);
        }

        // clean up values before query
        $values = array_unique($fieldValues);
        $values = array_filter($values, function ($v) {
            return !is_null($v);
        });
        if (empty($values)) {
            return;
        }

        switch ($relation->type) {
            case RelationSchema::BELONGS_TO:
                $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                    ServiceManager::getServiceNameById($relation->refServiceId) :
                    $this->getServiceName();
                $refSchema = $this->getTableSchema($refService, $relation->refTable);
                $refTable = $refSchema->getName(true);
                if (1 < count($relation->refField)) {
                    // todo How to handle multiple column foreign keys?
                    throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                }
                $refField = current($relation->refField);
                if (empty($refField = $refSchema->getColumn($refField))) {
                    throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
                }

                // Get records
                $refFieldName = $refField->getName(true);
                $extras[ApiOptions::FILTER] = "($refFieldName IN (" . implode(',', array_map([self::class, 'formatPkFilterValue'], $values)) . '))';
                $fields = array_get($extras, 'fields');
                if ($removeLater = static::addToFields($fields, $refFieldName)) {
                    $extras['fields'] = $fields;
                }
                $relatedRecords = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $extras);

                // Map the records back to data
                if (!empty($relatedRecords)) {
                    foreach ($fieldValues as $ndx => $fieldValue) {
                        if (empty($fieldValue)) {
                            continue;
                        }

                        foreach ($relatedRecords as $record) {
                            if ($fieldValue === array_get($record, $refFieldName)) {
                                if ($removeLater) {
                                    unset($record[$refFieldName]);
                                }
                                $data[$ndx][$relationName] = $record;
                                continue 2; // belongs_to only supports one related per record
                            }
                        }
                    }
                }
                break;
            case RelationSchema::HAS_ONE:
                $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                    ServiceManager::getServiceNameById($relation->refServiceId) :
                    $this->getServiceName();
                $refSchema = $this->getTableSchema($refService, $relation->refTable);
                $refTable = $refSchema->getName(true);
                if (1 < count($relation->refField)) {
                    // todo How to handle multiple column foreign keys?
                    throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                }
                $refField = current($relation->refField);
                if (empty($refField = $refSchema->getColumn($refField))) {
                    throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
                }

                // Get records
                $refFieldName = $refField->getName(true);
                $extras[ApiOptions::FILTER] = "($refFieldName IN (" . implode(',', array_map([self::class, 'formatPkFilterValue'], $values)) . '))';
                $fields = array_get($extras, 'fields');
                if ($removeLater = static::addToFields($fields, $refFieldName)) {
                    $extras['fields'] = $fields;
                }
                $relatedRecords = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $extras);

                // Map the records back to data
                if (!empty($relatedRecords)) {
                    foreach ($fieldValues as $ndx => $fieldValue) {
                        if (empty($fieldValue)) {
                            continue;
                        }

                        foreach ($relatedRecords as $record) {
                            if ($fieldValue === array_get($record, $refFieldName)) {
                                if ($removeLater) {
                                    unset($record[$refFieldName]);
                                }
                                $data[$ndx][$relationName] = $record;
                                continue 2; // has_one only supports one related per record
                            }
                        }
                    }
                }
                break;
            case RelationSchema::HAS_MANY:
                $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                    ServiceManager::getServiceNameById($relation->refServiceId) :
                    $this->getServiceName();
                $refSchema = $this->getTableSchema($refService, $relation->refTable);
                $refTable = $refSchema->getName(true);
                if (1 < count($relation->refField)) {
                    // todo How to handle multiple column foreign keys?
                    throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                }
                $refField = current($relation->refField);
                if (empty($refField = $refSchema->getColumn($refField))) {
                    throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
                }

                // Get records
                $refFieldName = $refField->getName(true);
                $extras[ApiOptions::FILTER] = "($refFieldName IN (" . implode(',', array_map([self::class, 'formatPkFilterValue'], $values)) . '))';
                $fields = array_get($extras, 'fields');
                if ($removeLater = static::addToFields($fields, $refFieldName)) {
                    $extras['fields'] = $fields;
                }
                $relatedRecords = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $extras);

                // Map the records back to data
                if (!empty($relatedRecords)) {
                    foreach ($fieldValues as $ndx => $fieldValue) {
                        if (empty($fieldValue)) {
                            continue;
                        }

                        foreach ($relatedRecords as $record) {
                            if ($fieldValue === array_get($record, $refFieldName)) {
                                if ($removeLater) {
                                    unset($record[$refFieldName]);
                                }
                                $data[$ndx][$relationName][] = $record;
                            }
                        }
                    }
                }
                break;
            case RelationSchema::MANY_MANY:
                $junctionService = ($this->getServiceId() !== $relation->junctionServiceId) ?
                    ServiceManager::getServiceNameById($relation->junctionServiceId) :
                    $this->getServiceName();
                $junctionSchema = $this->getTableSchema($junctionService, $relation->junctionTable);
                $junctionTable = $junctionSchema->getName(true);
                if (1 < count($relation->junctionField)) {
                    // todo How to handle multiple column foreign keys?
                    throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                }
                $junctionField = current($relation->junctionField);
                $junctionField = $junctionSchema->getColumn($junctionField);
                if (1 < count($relation->junctionRefField)) {
                    // todo How to handle multiple column foreign keys?
                    throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                }
                $junctionRefField = current($relation->junctionRefField);
                $junctionRefField = $junctionSchema->getColumn($junctionRefField);
                if (empty($junctionTable) ||
                    empty($junctionField) ||
                    empty($junctionRefField)
                ) {
                    throw new InternalServerErrorException('Many to many relationship not configured properly.');
                }

                // Get records
                $junctionFieldName = $junctionField->getName(true);
                $junctionRefFieldName = $junctionRefField->getName(true);
                $filter = "($junctionFieldName IN (" . implode(',', array_map([self::class, 'formatPkFilterValue'], $values)) . '))';
                $filter .= static::padOperator(DbLogicalOperators::AND_STR);
                $filter .= "($junctionRefFieldName " . DbComparisonOperators::IS_NOT_NULL . ')';
                $temp = [
                    ApiOptions::FILTER => $filter,
                    ApiOptions::FIELDS => [$junctionFieldName, $junctionRefFieldName]
                ];
                $junctionData = $this->retrieveVirtualRecords($junctionService, '_table/' . $junctionTable, $temp);
                if (!empty($junctionData)) {
                    $relatedIds = [];
                    foreach ($junctionData as $record) {
                        if (!is_null($rightValue = array_get($record, $junctionRefFieldName))) {
                            $relatedIds[] = $rightValue;
                        }
                    }
                    if (!empty($relatedIds)) {
                        $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                            ServiceManager::getServiceNameById($relation->refServiceId) :
                            $this->getServiceName();
                        $refSchema = $this->getTableSchema($refService, $relation->refTable);
                        $refTable = $refSchema->getName(true);
                        if (1 < count($relation->refField)) {
                            // todo How to handle multiple column foreign keys?
                            throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
                        }
                        $refField = current($relation->refField);
                        if (empty($refField = $refSchema->getColumn($refField))) {
                            throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
                        }
                        $refFieldName = $refField->getName(true);

                        // Get records
                        $filter = $refFieldName . ' IN (' . implode(',', array_map([self::class, 'formatPkFilterValue'], $relatedIds)) . ')';
                        $extras[ApiOptions::FILTER] = $filter;
                        $fields = array_get($extras, 'fields');
                        if ($removeLater = static::addToFields($fields, $refFieldName)) {
                            $extras['fields'] = $fields;
                        }
                        $relatedRecords = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $extras);
                        // For some bizarre reason, on Debian 9, duplicates of related tables are returned. (It returns the related table, multiplied by the 
                        // total number of records, e.g 8 records, 8 duplicates.) In fear of breaking things elsewhere, the below will check and delete
                        // any duplicate entries and update. If there aren't any to begin with, then nothing will change.
                        $relatedRecords = array_unique($relatedRecords, SORT_REGULAR);

                        // Map the records back to data
                        if (!empty($relatedRecords)) {
                            foreach ($fieldValues as $ndx => $fieldValue) {
                                if (empty($fieldValue)) {
                                    continue;
                                }

                                foreach ($junctionData as $junction) {
                                    if ($fieldValue === array_get($junction, $junctionFieldName)) {
                                        $rightValue = array_get($junction, $junctionRefFieldName);
                                        foreach ($relatedRecords as $record) {
                                            if ($rightValue === array_get($record, $refFieldName)) {
                                                if ($removeLater) {
                                                    unset($record[$refFieldName]);
                                                }
                                                $data[$ndx][$relationName][] = $record;
                                            }
                                        }
                                    }
                                }
                            }
                        }

                    }
                }
                break;
            default:
                throw new InternalServerErrorException('Invalid relationship type detected.');
                break;
        }
    }

    /**
     * @param RelationSchema $relation
     * @param array          $record
     * @param array          $parent
     *
     * @throws BadRequestException
     * @return void
     */
    protected function updateBelongsTo(RelationSchema $relation, &$record, $parent, $context = null)
    {
        try {
            $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                ServiceManager::getServiceNameById($relation->refServiceId) :
                $this->getServiceName();
            $refSchema = $this->getTableSchema($refService, $relation->refTable);
            $refTable = $refSchema->getName(true);
            if (1 < count($relation->refField)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $refField = current($relation->refField);
            if (empty($refField = $refSchema->getColumn($refField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
            }

            $pkFields = $refSchema->getPrimaryKeyColumns();
            if (1 < count($pkFields)) {
                // todo How to handle multiple primary keys?
                throw new NotImplementedException("Relating records with multiple field primary keys is not currently supported.");
            } else {
                $pkField = current($pkFields);
            }

            $pkAutoSet = $pkField->autoIncrement;
            $pkFieldAlias = $pkField->getName(true);

            // figure out which batch each related record falls into
            $insertMany = [];
            $updateMany = [];
            $id = array_get($parent, $pkFieldAlias);
            if (is_null($id)) {
                if (!$pkAutoSet) {
                    throw new BadRequestException("Related record has no primary key value for '$pkFieldAlias'.");
                }

                // create new parent record
                $insertMany[] = $parent;
            } else {
                // update or insert a parent
                // Get records
                $filterVal = self::formatPkFilterValue($id);
                $temp = [ApiOptions::FILTER => "$pkFieldAlias = $filterVal"];
                $matchIds = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $temp);

                if ($found = static::findRecordByNameValue($matchIds, $pkFieldAlias, $id)) {
                    $updateMany[] = $parent;
                } else {
                    // When rollback or continue mode is active, validate that referenced
                    // records exist rather than silently creating new ones
                    if ($context && ($context->shouldRollback() || $context->shouldContinue())) {
                        throw new BadRequestException(
                            "Related record with $pkFieldAlias = $id not found in $refTable."
                        );
                    }
                    $insertMany[] = $parent;
                }
            }

            if (!empty($insertMany)) {
                if (!empty($newIds = $this->createForeignRecords($refService, $refSchema, $insertMany, $context))) {
                    if ($relation->refField[0] === $pkFieldAlias) {
                        $record[$relation->field[0]] = array_get(reset($newIds), $pkFieldAlias);
                    } else {
                        $record[$relation->field[0]] = array_get(reset($insertMany), $relation->refField[0]);
                    }
                }
            }

            if (!empty($updateMany)) {
                $this->updateForeignRecords($refService, $refSchema, $pkField, $updateMany, $context);
            }
        } catch (\Exception $ex) {
            throw new BadRequestException("Failed to update belongs-to assignment.\n{$ex->getMessage()}");
        }
    }

    /**
     * @param TableSchema    $one_table
     * @param array          $parent_record
     * @param RelationSchema $relation
     * @param array          $child_record
     * @param bool           $allow_delete
     *
     * @return void
     * @throws BadRequestException
     * @throws NotImplementedException
     */
    protected function assignOneToOne(
        TableSchema $one_table,
        $parent_record,
        RelationSchema $relation,
        $child_record,
        $allow_delete = false,
        $context = null
    ) {
        if (1 < count($relation->field)) {
            // todo How to handle multiple column foreign keys?
            throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
        }
        $relField = current($relation->field);
        // update currently only supports one id field
        if (empty($parent_id = array_get($parent_record, $relField))) {
            throw new BadRequestException("The {$one_table->getName(true)} id can not be empty.");
        }

        try {
            $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                ServiceManager::getServiceNameById($relation->refServiceId) :
                $this->getServiceName();
            $refSchema = $this->getTableSchema($refService, $relation->refTable);
            $refTable = $refSchema->getName(true);
            if (1 < count($relation->field)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $refField = current($relation->refField);
            if (empty($refField = $refSchema->getColumn($refField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
            }

            $pkFields = $refSchema->getPrimaryKeyColumns();
            if (1 < count($pkFields)) {
                // todo How to handle multiple primary keys?
                throw new NotImplementedException("Relating records with multiple field primary keys is not currently supported.");
            } else {
                $pkField = current($pkFields);
            }

            $pkAutoSet = $pkField->autoIncrement;
            $pkFieldAlias = $pkField->getName(true);
            $refFieldAlias = $refField->getName(true);
            $deleteRelated = (!$refField->allowNull && $allow_delete);

            if (empty($child_record)) {
                // Get record
                $temp = [
                    ApiOptions::FILTER => $refFieldAlias . ' = ' . self::formatPkFilterValue($parent_id),
                    ApiOptions::FIELDS => $pkFieldAlias,
                ];
                $matchIds = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $temp);
                foreach ($matchIds as $record) {
                    // disown this child or delete them
                    if ($deleteRelated) {
                        $deleteId = array_get($record, $pkFieldAlias);
                        // destroy linked children that can't stand alone - sounds sinister
                        $this->deleteForeignRecords($refService, $refSchema, $pkField, [$deleteId]);
                    } else {
                        $disownId = array_get($record, $pkFieldAlias);
                        // disown/un-relate/unlink linked children
                        $updates = [$refFieldAlias => null];
                        $this->updateForeignRecordsByIds($refService, $refSchema, $pkField, [$disownId], $updates);
                    }
                }

            } else {
                $id = array_get($child_record, $pkFieldAlias);
                if (is_null($id)) {
                    if (!$pkAutoSet) {
                        throw new BadRequestException("Related record has no primary key value for '$pkFieldAlias'.");
                    }

                    // create new child record
                    $child_record[$refFieldAlias] = $parent_id; // assign relationship
                    $this->createForeignRecords($refService, $refSchema, [$child_record]);
                } else {
                    if (array_key_exists($refFieldAlias, $child_record)) {
                        if (null == array_get($child_record, $refFieldAlias)) {
                            // disown this child or delete them
                            if ($deleteRelated) {
                                // destroy linked children that can't stand alone - sounds sinister
                                $this->deleteForeignRecords($refService, $refSchema, $pkField, [$id]);
                            } elseif (count($child_record) > 1) {
                                $child_record[$refFieldAlias] = null; // assign relationship
                                $this->updateForeignRecords($refService, $refSchema, $pkField, [$child_record]);
                            } else {
                                // disown/un-relate/unlink linked children
                                $updates = [$refFieldAlias => null];
                                $this->updateForeignRecordsByIds($refService, $refSchema, $pkField, [$id], $updates);
                            }
                        }
                    }

                    // update or upsert this child
                    if (count($child_record) > 1) {
                        $child_record[$refFieldAlias] = $parent_id; // assign relationship
                        if ($pkAutoSet) {
                            $this->updateForeignRecords($refService, $refSchema, $pkField, [$child_record]);
                        } else {
                            $temp = [ApiOptions::FILTER => $pkFieldAlias . ' = ' . self::formatPkFilterValue($id)];
                            $matchIds = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $temp);
                            if ($found = static::findRecordByNameValue($matchIds, $pkFieldAlias, $id)) {
                                $this->updateForeignRecords($refService, $refSchema, $pkField, [$child_record]);
                            } else {
                                $this->createForeignRecords($refService, $refSchema, [$child_record]);
                            }
                        }
                    } else {
                        // adopt/relate/link unlinked children
                        $updates = [$refFieldAlias => $parent_id];
                        $this->updateForeignRecordsByIds($refService, $refSchema, $pkField, [$id], $updates);
                    }
                }
            }
        } catch (\Exception $ex) {
            throw new BadRequestException("Failed to update many to one assignment.\n{$ex->getMessage()}");
        }
    }

    /**
     * @param TableSchema    $one_table
     * @param array          $one_record
     * @param RelationSchema $relation
     * @param array          $many_records
     * @param bool           $allow_delete
     *
     * @return void
     * @throws BadRequestException
     * @throws NotImplementedException
     */
    protected function assignManyToOne(
        TableSchema $one_table,
        $one_record,
        RelationSchema $relation,
        $many_records = [],
        $allow_delete = false,
        $context = null
    ) {
        // update currently only supports one id field
        if (1 < count($relation->field)) {
            // todo How to handle multiple column foreign keys?
            throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
        }
        $relField = current($relation->field);
        if (empty($one_id = array_get($one_record, strtolower($relField)))) {
            throw new BadRequestException("The {$one_table->getName(true)} referencing field $relField can not be empty.");
        }

        try {
            $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                ServiceManager::getServiceNameById($relation->refServiceId) :
                $this->getServiceName();
            $refSchema = $this->getTableSchema($refService, $relation->refTable);
            $refTable = $refSchema->getName(true);
            if (1 < count($relation->refField)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $refField = current($relation->refField);
            if (empty($refField = $refSchema->getColumn($refField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
            }

            $pkFields = $refSchema->getPrimaryKeyColumns();
            if (1 < count($pkFields)) {
                // todo How to handle multiple primary keys?
                throw new NotImplementedException("Relating records with multiple field primary keys is not currently supported.");
            }

            $pkField = current($pkFields);
            $pkAutoSet = $pkField->autoIncrement;
            $pkFieldAlias = $pkField->getName(true);
            $refFieldAlias = $refField->getName(true);
            $deleteRelated = (!$refField->allowNull && $allow_delete);

            // figure out which batch each related record falls into
            $relateMany = [];
            $disownMany = [];
            $insertMany = [];
            $updateMany = [];
            $upsertMany = [];
            $deleteMany = [];
            foreach ($many_records as $item) {
                $id = array_get($item, $pkFieldAlias);
                if (is_null($id)) {
                    if (!$pkAutoSet) {
                        throw new BadRequestException("Related record has no primary key value for '$pkFieldAlias'.");
                    }

                    // create new child record
                    $item[$refFieldAlias] = $one_id; // assign relationship
                    $insertMany[] = $item;
                } else {
                    if (array_key_exists($refFieldAlias, $item)) {
                        if (null == array_get($item, $refFieldAlias)) {
                            // disown this child or delete them
                            if ($deleteRelated) {
                                $deleteMany[] = $id;
                            } elseif (count($item) > 1) {
                                $item[$refFieldAlias] = null; // assign relationship
                                $updateMany[] = $item;
                            } else {
                                $disownMany[] = $id;
                            }

                            continue;
                        }
                    }

                    // update or upsert this child
                    if (count($item) > 1) {
                        $item[$refFieldAlias] = $one_id; // assign relationship
                        if ($pkAutoSet) {
                            $updateMany[] = $item;
                        } else {
                            $upsertMany[$id] = $item;
                        }
                    } else {
                        $relateMany[] = $id;
                    }
                }
            }

            // resolve any upsert situations
            if (!empty($upsertMany)) {
                // Get records
                $checkIds = array_keys($upsertMany);
                $safeCheckIds = array_map(static fn ($v) => self::formatPkFilterValue($v), $checkIds);
                if (count($safeCheckIds) > 1) {
                    $filter = $pkFieldAlias . ' IN (' . implode(',', $safeCheckIds) . ')';
                } else {
                    $filter = $pkFieldAlias . ' = ' . $safeCheckIds[0];
                }
                $temp = [ApiOptions::FILTER => $filter];
                $matchIds = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $temp);

                foreach ($upsertMany as $uId => $record) {
                    if ($found = static::findRecordByNameValue($matchIds, $pkFieldAlias, $uId)) {
                        $updateMany[] = $record;
                    } else {
                        $insertMany[] = $record;
                    }
                }
            }

            // Now handle the batches
            if (!empty($insertMany)) {
                // create new children
                $this->createForeignRecords($refService, $refSchema, $insertMany);
            }

            if (!empty($deleteMany)) {
                // destroy linked children that can't stand alone - sounds sinister
                $this->deleteForeignRecords($refService, $refSchema, $pkField, $deleteMany);
            }

            if (!empty($updateMany)) {
                $this->updateForeignRecords($refService, $refSchema, $pkField, $updateMany);
            }

            if (!empty($relateMany)) {
                // adopt/relate/link unlinked children
                $updates = [$refFieldAlias => $one_id];
                $this->updateForeignRecordsByIds($refService, $refSchema, $pkField, $relateMany, $updates);
            }

            if (!empty($disownMany)) {
                // disown/un-relate/unlink linked children
                $updates = [$refFieldAlias => null];
                $this->updateForeignRecordsByIds($refService, $refSchema, $pkField, $disownMany, $updates);
            }
        } catch (\Exception $ex) {
            throw new BadRequestException("Failed to update many to one assignment.\n{$ex->getMessage()}");
        }
    }

    protected function createForeignRecords($service, TableSchema $schema, $records, $context = null)
    {
        $newIds = $this->handleVirtualRecords($service, '_table/' . $schema->getName(true), Verbs::POST, $records, null, $context);

        // Register compensating DELETE for cross-service rollback
        if ($context && $context->shouldRollback() && !empty($newIds) && ($service !== $this->getServiceName())) {
            $pkFields = $schema->getPrimaryKeyColumns();
            $pkField = current($pkFields);
            if ($pkField) {
                $pkAlias = $pkField->getName(true);
                $ids = [];
                foreach ($newIds as $newId) {
                    $val = is_array($newId) ? array_get($newId, $pkAlias) : $newId;
                    if (!empty($val)) {
                        $ids[] = $val;
                    }
                }
                if (!empty($ids)) {
                    $context->addCompensatingAction(
                        $service,
                        '_table/' . $schema->getName(true),
                        Verbs::DELETE,
                        null,
                        [ApiOptions::IDS => implode(',', $ids), ApiOptions::ID_FIELD => $pkAlias]
                    );
                }
            }
        }

        return $newIds;
    }

    protected function updateForeignRecords(
        $service,
        TableSchema $schema,
        ColumnSchema $linkerField,
        $records,
        $context = null
    ) {
        // For cross-service rollback, fetch original state before updating
        if ($context && $context->shouldRollback() && ($service !== $this->getServiceName()) && !empty($records)) {
            $pkFields = $schema->getPrimaryKeyColumns();
            $pkField = current($pkFields);
            if ($pkField) {
                $pkAlias = $pkField->getName(true);
                $ids = [];
                foreach ($records as $record) {
                    $val = array_get($record, $pkAlias);
                    if (!empty($val)) {
                        $ids[] = $val;
                    }
                }
                if (!empty($ids)) {
                    $temp = [ApiOptions::IDS => implode(',', $ids), ApiOptions::ID_FIELD => $pkAlias];
                    $originals = $this->retrieveVirtualRecords($service, '_table/' . $schema->getName(true), $temp);
                    if (!empty($originals)) {
                        $context->addCompensatingAction(
                            $service,
                            '_table/' . $schema->getName(true),
                            Verbs::PATCH,
                            $originals
                        );
                    }
                }
            }
        }

        $this->handleVirtualRecords($service, '_table/' . $schema->getName(true), Verbs::PATCH, $records, null, $context);
    }

    protected function updateForeignRecordsByIds(
        $service,
        TableSchema $schema,
        ColumnSchema $linkerField,
        $linkerIds,
        $record,
        $context = null
    ) {
        // For cross-service rollback, fetch original state before updating
        if ($context && $context->shouldRollback() && ($service !== $this->getServiceName()) && !empty($linkerIds)) {
            $fetchTemp = [ApiOptions::IDS => $linkerIds, ApiOptions::ID_FIELD => $linkerField->getName(true)];
            $originals = $this->retrieveVirtualRecords($service, '_table/' . $schema->getName(true), $fetchTemp);
            if (!empty($originals)) {
                $context->addCompensatingAction(
                    $service,
                    '_table/' . $schema->getName(true),
                    Verbs::PATCH,
                    $originals
                );
            }
        }

        $temp = [ApiOptions::IDS => $linkerIds, ApiOptions::ID_FIELD => $linkerField->getName(true)];
        $this->handleVirtualRecords($service, '_table/' . $schema->getName(true), Verbs::PATCH, $record, $temp, $context);
    }

    protected function deleteForeignRecords(
        $service,
        TableSchema $schema,
        ColumnSchema $linkerField,
        $linkerIds,
        $addCondition = null,
        $context = null
    ) {
        if (!empty($addCondition) && is_array($addCondition)) {
            $filter = '(' . $linkerField->getName(true) . ' IN (' . implode(',', array_map([self::class, 'formatPkFilterValue'], $linkerIds)) . '))';
            foreach ($addCondition as $key => $value) {
                $column = $schema->getColumn($key);
                $filter .= ' AND (' . $column->getName(true) . ' = ' . self::formatPkFilterValue($value) . ')';
            }
            $temp = [ApiOptions::FILTER => $filter];
        } else {
            $temp = [ApiOptions::IDS => $linkerIds, ApiOptions::ID_FIELD => $linkerField->getName(true)];
        }

        // For cross-service rollback, fetch records before deleting
        if ($context && $context->shouldRollback() && ($service !== $this->getServiceName())) {
            $originals = $this->retrieveVirtualRecords($service, '_table/' . $schema->getName(true), $temp);
            if (!empty($originals)) {
                $context->addCompensatingAction(
                    $service,
                    '_table/' . $schema->getName(true),
                    Verbs::POST,
                    $originals
                );
            }
        }

        $this->handleVirtualRecords($service, '_table/' . $schema->getName(true), Verbs::DELETE, null, $temp, $context);
    }

    /**
     * @param TableSchema    $one_table
     * @param array          $one_record
     * @param RelationSchema $relation
     * @param array          $many_records
     *
     * @throws InternalServerErrorException
     * @throws BadRequestException
     * @return void
     */
    protected function assignManyToOneByJunction(
        TableSchema $one_table,
        $one_record,
        RelationSchema $relation,
        $many_records = [],
        $context = null
    ) {
        if (1 < count($relation->field)) {
            // todo How to handle multiple column foreign keys?
            throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
        }
        $relField = current($relation->field);
        if (empty($one_id = array_get($one_record, strtolower($relField)))) {
            throw new BadRequestException("The {$one_table->getName(true)} id can not be empty.");
        }
        $oneIdValue = self::formatPkFilterValue($one_id);

        try {
            $onePkFields = $one_table->getPrimaryKeyColumns();
            if (1 < count($onePkFields)) {
                // todo How to handle multiple primary keys?
                throw new NotImplementedException("Relating records with multiple field primary keys is not currently supported.");
            } else {
                $onePkField = current($onePkFields);
            }
            if (empty($onePkField)) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. No primary key detected.");
            }

            $refService = ($this->getServiceId() !== $relation->refServiceId) ?
                ServiceManager::getServiceNameById($relation->refServiceId) :
                $this->getServiceName();
            $refSchema = $this->getTableSchema($refService, $relation->refTable);
            $refTable = $refSchema->getName(true);
            if (1 < count($relation->refField)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $refField = current($relation->refField);
            if (empty($refField = $refSchema->getColumn($refField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->refField} not found.");
            }

            $refPkFields = $refSchema->getPrimaryKeyColumns();
            if (1 < count($refPkFields)) {
                // todo How to handle multiple primary keys?
                throw new NotImplementedException("Relating records with multiple field primary keys is not currently supported.");
            } else {
                $refPkField = current($refPkFields);
            }
            if (empty($refPkField)) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. No primary key detected.");
            }

            $junctionService = ($this->getServiceId() !== $relation->junctionServiceId) ?
                ServiceManager::getServiceNameById($relation->junctionServiceId) :
                $this->getServiceName();
            $junctionSchema = $this->getTableSchema($junctionService, $relation->junctionTable);
            $junctionTable = $junctionSchema->getName(true);
            if (1 < count($relation->junctionField)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $junctionField = current($relation->junctionField);
            if (empty($junctionField = $junctionSchema->getColumn($junctionField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->junctionField} not found.");
            }
            if (1 < count($relation->junctionField)) {
                // todo How to handle multiple column foreign keys?
                throw new NotImplementedException("Relating records with multi-column foreign keys is not currently supported.");
            }
            $junctionRefField = current($relation->junctionRefField);
            if (empty($junctionRefField = $junctionSchema->getColumn($junctionRefField))) {
                throw new InternalServerErrorException("Incorrect relationship configuration detected. Field '{$relation->junctionRefField} not found.");
            }

            // Get records
            $filter = "({$junctionField->getName(true)} = $oneIdValue) AND ({$junctionRefField->getName(true)} IS NOT NULL)";
            $temp = [ApiOptions::FILTER => $filter, ApiOptions::FIELDS => $junctionRefField->getName(true)];

            $maps = $this->retrieveVirtualRecords($junctionService, '_table/' . $junctionTable, $temp);

            $createMap = []; // map records to create
            $deleteMap = []; // ids of 'many' records to delete from maps
            $insertMany = [];
            $updateMany = [];
            $upsertMany = [];

            $pkAutoSet = $refPkField->autoIncrement;
            $refPkFieldAlias = $refPkField->getName(true);
            foreach ($many_records as $item) {
                $id = array_get($item, $refPkFieldAlias);
                if (is_null($id)) {
                    if (!$pkAutoSet) {
                        throw new BadRequestException("Related record has no primary key value for '$refPkFieldAlias'.");
                    }

                    // create new child record
                    $insertMany[] = $item;
                } else {
                    // pk fields exists, must be dealing with existing 'many' record
                    $oneLookup = $one_table->getName(true) . '.' . $onePkField->getName(true);
                    if (array_key_exists($oneLookup, $item)) {
                        if (null == array_get($item, $oneLookup)) {
                            // delete this relationship
                            $deleteMap[] = $id;
                            continue;
                        }
                    }

                    // update the 'many' record if more than the above fields
                    if (count($item) > 1) {
                        if ($pkAutoSet) {
                            $updateMany[] = $item;
                        } else {
                            $upsertMany[$id] = $item;
                        }
                    }

                    // if relationship doesn't exist, create it
                    foreach ($maps as $map) {
                        if (array_get($map, $junctionRefField->getName(true)) == $id) {
                            continue 2; // got what we need from this one
                        }
                    }

                    $createMap[] = [$junctionRefField->getName(true) => $id, $junctionField->getName(true) => $one_id];
                }
            }

            // resolve any upsert situations
            if (!empty($upsertMany)) {
                // Get records
                $checkIds = array_keys($upsertMany);
                if (count($checkIds) > 1) {
                    $filter = $refPkFieldAlias . ' IN (' . implode(',', array_map([self::class, 'formatPkFilterValue'], $checkIds)) . ')';
                } else {
                    $filter = $refPkFieldAlias . ' = ' . self::formatPkFilterValue($checkIds[0]);
                }
                $temp = [ApiOptions::FILTER => $filter];
                $matchIds = $this->retrieveVirtualRecords($refService, '_table/' . $refTable, $temp);

                foreach ($upsertMany as $uId => $record) {
                    if ($found = static::findRecordByNameValue($matchIds, $refPkFieldAlias, $uId)) {
                        $updateMany[] = $record;
                    } else {
                        $insertMany[] = $record;
                    }
                }
            }

            if (!empty($insertMany)) {
                $refIds = $this->createForeignRecords($refService, $refSchema, $insertMany);
                // create new many records
                foreach ($refIds as $refId) {
                    if (!empty($refId)) {
                        $createMap[] = [
                            $junctionRefField->getName(true) => array_get($refId, $refPkFieldAlias),
                            $junctionField->getName(true)    => $one_id
                        ];
                    }
                }
            }

            if (!empty($updateMany)) {
                // update existing many records
                $this->updateForeignRecords($refService, $refSchema, $refPkField, $updateMany);
            }

            if (!empty($createMap)) {
                $this->createForeignRecords($junctionService, $junctionSchema, $createMap);
            }

            if (!empty($deleteMap)) {
                $addCondition = [$junctionField->getName() => $one_id];
                $this->deleteForeignRecords($junctionService, $junctionSchema, $junctionRefField, $deleteMap,
                    $addCondition);
            }
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Failed to update many to one map assignment.\n{$ex->getMessage()}");
        }
    }

    // Helper function for record usage

    /**
     * @param $table_name
     *
     * @return ColumnSchema[]
     * @throws \Exception
     */
    protected function getFieldsInfo($table_name)
    {
        $table = $this->getTableSchema(null, $table_name);
        if (!$table) {
            throw new NotFoundException("Table '$table_name' does not exist in the database.");
        }

        return $table->getColumns(true);
    }

    /**
     * @param $table_name
     *
     * @return RelationSchema[]
     * @throws \Exception
     */
    protected function describeTableRelated($table_name)
    {
        $table = $this->getTableSchema(null, $table_name);
        if (!$table) {
            throw new NotFoundException("Table '$table_name' does not exist in the database.");
        }

        return $table->getRelations(true);
    }

    /**
     * @param      $table
     * @param null $fields_info
     * @param null $requested_fields
     * @param null $requested_types
     *
     * @return mixed
     */
    abstract protected function getIdsInfo(
        $table,
        $fields_info = null,
        &$requested_fields = null,
        $requested_types = null
    );

    /**
     * @param ColumnSchema[] $id_info
     *
     * @return array
     */
    protected function getIdFieldsFromInfo($id_info)
    {
        $fields = [];
        foreach ($id_info as $info) {
            $fields[] = $info->name;
        }

        return $fields;
    }

    /**
     * @param array          $record
     * @param ColumnSchema[] $ids_info
     * @param null           $extras
     * @param bool           $on_create
     * @param bool           $remove
     *
     * @return array|bool|int|mixed|null|string
     */
    protected function checkForIds(&$record, $ids_info, $extras = null, $on_create = false, $remove = false)
    {
        $id = null;
        if (!empty($ids_info)) {
            if (1 == count($ids_info)) {
                $info = $ids_info[0];
                $name = $info->getName(true);
                if (is_array($record)) {
                    $value = array_get($record, $name);
                    if ($remove) {
                        unset($record[$name]);
                    }
                } else {
                    $value = $record;
                }
                if (!is_null($value)) {
                    if (!is_array($value)) {
                        $value = $this->parent->getSchema()->typecastToNative($value, $info);
                    }
                    $id = $value;
                } else {
                    // could be passed in as a parameter affecting all records
                    $param = array_get($extras, $name);
                    if ($on_create && $info->getRequired() && empty($param)) {
                        return false;
                    }
                }
            } else {
                $id = [];
                foreach ($ids_info as $info) {
                    $name = $info->getName(true);
                    if (is_array($record)) {
                        $value = array_get($record, $name);
                        if ($remove) {
                            unset($record[$name]);
                        }
                    } else {
                        $value = $record;
                    }
                    if (!is_null($value)) {
                        if (!is_array($value)) {
                            $value = $this->parent->getSchema()->typecastToNative($value, $info);
                        }
                        $id[$name] = $value;
                    } else {
                        // could be passed in as a parameter affecting all records
                        $param = array_get($extras, $name);
                        if ($on_create && $info->getRequired() && empty($param)) {
                            return false;
                        }
                    }
                }
            }
        }

        if (!is_null($id)) {
            return $id;
        } elseif ($on_create) {
            return null;
        }

        return false;
    }

    protected function getCurrentTimestamp()
    {
        return time();
    }

    /**
     * @param mixed        $value
     * @param ColumnSchema $field_info
     * @param boolean      $for_update
     *
     * @return mixed
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \Exception
     */
    protected function parseValueForSet($value, $field_info, $for_update = false)
    {
        $value = $this->parent->getSchema()->typecastToNative($value, $field_info);

        if (!empty($function = $field_info->getDbFunction($for_update ? DbFunctionUses::UPDATE : DbFunctionUses::INSERT))) {
            // SECURITY FIX: use quoteValue() instead of bare string interpolation to prevent
            // SQL injection via db_function templates. quoteValue() calls PDO::quote() (with a
            // driver-specific fallback) so single quotes and other metacharacters in user-supplied
            // string values are properly escaped before being embedded in the SQL expression.
            if (is_string($value)) {
                $quotedValue = $this->parent->getSchema()->quoteValue($value);
            } else {
                $quotedValue = $value;
            }
            $function = str_ireplace('{value}', $quotedValue, $function);
            $value = $this->parent->getConnection()->raw($function);
        }

        return $value;
    }

    /**
     * @return boolean
     */
    protected function restrictFieldsToDefined()
    {
        return false;
    }

    /**
     * @param array          $record
     * @param ColumnSchema[] $fields_info
     * @param array          $filter_info
     * @param bool           $for_update
     * @param array          $old_record
     *
     * @return array
     * @throws \Exception
     */
    protected function parseRecord($record, $fields_info, $filter_info = null, $for_update = false, $old_record = null)
    {
        $record = $this->interpretRecordValues($record);

        $parsed = ($this->restrictFieldsToDefined() ? [] : $record);
        if (!empty($fields_info)) {
            $record = array_change_key_case($record, CASE_LOWER);

            foreach ($fields_info as $fieldInfo) {
                // add or override for specific fields
                switch ($fieldInfo->type) {
                    case DbSimpleTypes::TYPE_TIMESTAMP_ON_CREATE:
                        if (!$for_update) {
                            $parsed[$fieldInfo->name] = $this->getCurrentTimestamp();
                        }
                        break;
                    case DbSimpleTypes::TYPE_TIMESTAMP_ON_UPDATE:
                        $parsed[$fieldInfo->name] = $this->getCurrentTimestamp();
                        break;
                    case DbSimpleTypes::TYPE_USER_ID_ON_CREATE:
                        if (!$for_update) {
                            $userId = Session::getCurrentUserId();
                            if (isset($userId)) {
                                $parsed[$fieldInfo->name] = $userId;
                            }
                        }
                        break;
                    case DbSimpleTypes::TYPE_USER_ID_ON_UPDATE:
                        $userId = Session::getCurrentUserId();
                        if (isset($userId)) {
                            $parsed[$fieldInfo->name] = $userId;
                        }
                        break;
                    case DbSimpleTypes::TYPE_BINARY:
                        // base64-encoded content, or an http or https URL whose content is stored
                        $name = strtolower($fieldInfo->getName(true));
                        if (!array_key_exists($name, $record)) {
                            if ($fieldInfo->getRequired() && !$for_update) {
                                throw new BadRequestException("Required field '$name' can not be NULL.");
                            }
                            break;
                        }
                        $fieldVal = $record[$name];
                        if (is_array($fieldVal) && empty($fieldVal)) {
                            $fieldVal = null;
                        }
                        if (is_null($fieldVal)) {
                            if (!$fieldInfo->allowNull) {
                                throw new BadRequestException("Field '$name' can not be NULL.");
                            }
                            $parsed[$fieldInfo->name] = null;
                        } elseif (BinaryUrlReader::isUrl($fieldVal)) {
                            $parsed[$fieldInfo->name] = BinaryUrlReader::fromConfig()->read($name, $fieldVal);
                        } elseif (is_scalar($fieldVal)) {
                            $parsed[$fieldInfo->name] = base64_decode((string)$fieldVal);
                        } else {
                            throw new BadRequestException(
                                "Field '$name' takes base64-encoded content or an http or https URL."
                            );
                        }
                        break;
                    default:
                        $name = strtolower($fieldInfo->getName(true));
                        // need to check for virtual or api_read_only validation here.
                        if ($fieldInfo->isVirtual ||
                            isset($fieldInfo->validation, $fieldInfo->validation['api_read_only'])
                        ) {
                            unset($record[$name]);
                            continue 2;
                        }
                        // need to check for id in record and remove it, as some DBs complain.
                        if ($for_update && (DbSimpleTypes::TYPE_ID === $fieldInfo->type)) {
                            unset($record[$name]);
                            continue 2;
                        }
                        if (array_key_exists($name, $record)) {
                            $fieldVal = array_get($record, $name);
                            // due to conversion from XML to array, null or empty xml elements have the array value of an empty array
                            if (is_array($fieldVal) && empty($fieldVal)) {
                                $fieldVal = null;
                            }

                            if (is_null($fieldVal) && !$fieldInfo->allowNull) {
                                throw new BadRequestException("Field '$name' can not be NULL.");
                            }

                            /** validations **/
                            if (!static::validateFieldValue(
                                $fieldInfo->getName(true),
                                $fieldVal,
                                $fieldInfo->validation,
                                $for_update,
                                $fieldInfo
                            )
                            ) {
                                // if invalid and exception not thrown, drop it
                                unset($record[$name]);
                                continue 2;
                            }

                            try {
                                $fieldVal = $this->parseValueForSet($fieldVal, $fieldInfo, $for_update);
                            } catch (ForbiddenException $ex) {
                                unset($record[$name]);
                                continue 2;
                            }

                            $parsed[$fieldInfo->name] = $fieldVal;
                            unset($record[$name]);
                        } else {
                            // if field is required, kick back error
                            if ($fieldInfo->getRequired() && !$for_update) {
                                throw new BadRequestException("Required field '$name' can not be NULL.");
                            }
                            break;
                        }
                        break;
                }
            }
        }

        if (!empty($filter_info)) {
            $this->validateRecord($parsed, $filter_info, $for_update, $old_record, $fields_info);
        }

        return $parsed;
    }

    /**
     * @param array $record
     * @param array $filter_info
     * @param bool  $for_update
     * @param array $old_record
     * @param ColumnSchema[] $fields_info
     *
     * @throws \Exception
     */
    protected function validateRecord(
        $record,
        $filter_info,
        $for_update = false,
        $old_record = null,
        $fields_info = null
    ) {
        $record = array_change_key_case($record, CASE_LOWER);
        $filters = array_get($filter_info, 'filters');

        if (empty($filters) || empty($record)) {
            return;
        }

        $combiner = array_get($filter_info, 'filter_op') ?: 'and';
        $reason = null;
        $undecided = false;
        foreach ($filters as $filter) {
            $filterField = strtolower(array_get($filter, 'name'));
            $operator = static::normalizeOperator(array_get($filter, 'operator'));
            $column = static::readsLikeSql() ? (((array)$fields_info)[$filterField] ?? null) : null;
            $filterValue = $this->filterValueForRecord($operator, array_get($filter, 'value'), $column);
            $asText = $column && in_array($column->type, [DbSimpleTypes::TYPE_STRING, DbSimpleTypes::TYPE_TEXT]);
            $foundInRecord = (is_array($record)) ? array_key_exists($filterField, $record) : false;
            $recordValue = array_get($record, $filterField);

            $old_record = (array)$old_record;
            $foundInOld = array_key_exists($filterField, $old_record);
            $oldValue = array_get($old_record, $filterField);
            $compareFound = ($foundInRecord || ($for_update && $foundInOld));
            $compareValue = $foundInRecord ? $recordValue : ($for_update ? $oldValue : null);

            $reason = null;
            if ($for_update && !$compareFound) {
                // not being set, filter on update will check old record
                $undecided = true;
                continue;
            }

            if (!static::compareByOperator($operator, $compareFound, $compareValue, $filterValue, $asText)) {
                $reason = "Denied access to some of the requested fields.";
            }

            switch (strtolower($combiner)) {
                case 'and':
                    if (!empty($reason)) {
                        // any reason is a good reason to bail
                        throw new ForbiddenException($reason);
                    }
                    break;
                case 'or':
                    if (empty($reason)) {
                        // at least one was successful
                        return;
                    }
                    break;
                default:
                    throw new InternalServerErrorException('Invalid server configuration detected.');
            }
        }

        if (!empty($reason) && !$undecided) {
            // combined with OR, and none of the conditions was met
            throw new ForbiddenException($reason);
        }
    }

    /**
     * Whether conditions on records follow the rules of SQL: a comparison with null is never met, % and _ are
     * wildcards in text conditions, and values are read by the type of their column.
     *
     * @return bool
     */
    protected static function readsLikeSql()
    {
        return true;
    }

    /**
     * An operator as DbComparisonOperators spells it, whatever its letter case.
     *
     * @param string $operator
     *
     * @return string
     */
    protected static function normalizeOperator($operator)
    {
        $operator = strtoupper(preg_replace('/\s+/', ' ', trim((string)$operator)));

        return [
            DbComparisonOperators::EQ_STR  => DbComparisonOperators::EQ,
            DbComparisonOperators::NE_STR  => DbComparisonOperators::NE,
            DbComparisonOperators::NE_2    => DbComparisonOperators::NE,
            DbComparisonOperators::GT_STR  => DbComparisonOperators::GT,
            DbComparisonOperators::GTE_STR => DbComparisonOperators::GTE,
            DbComparisonOperators::LT_STR  => DbComparisonOperators::LT,
            DbComparisonOperators::LTE_STR => DbComparisonOperators::LTE,
        ][$operator] ?? $operator;
    }

    /**
     * The value of a server-side filter, made ready for compareByOperator(): a list for IN and NOT IN, text for
     * the text operators, otherwise one value.
     *
     * @param string            $operator As from normalizeOperator()
     * @param mixed             $value
     * @param ColumnSchema|null $column
     *
     * @return mixed
     */
    protected function filterValueForRecord($operator, $value, $column = null)
    {
        switch ($operator) {
            case DbComparisonOperators::IN:
            case DbComparisonOperators::NOT_IN:
                return array_map(function ($each) use ($column) {
                    return $this->typedFilterValue($each, $column);
                }, static::filterValueList($value));
            case DbComparisonOperators::LIKE:
            case DbComparisonOperators::CONTAINS:
            case DbComparisonOperators::STARTS_WITH:
            case DbComparisonOperators::ENDS_WITH:
                $value = (string)$value;
                Session::replaceLookups($value);

                return static::unquoteFilterValue(trim((string)$value));
            default:
                return $this->typedFilterValue($value, $column);
        }
    }

    /**
     * One value of a filter as its column takes it, like the value that is written.
     *
     * @param mixed             $value
     * @param ColumnSchema|null $column
     *
     * @return mixed
     */
    protected function typedFilterValue($value, $column = null)
    {
        if (!$column || !is_string($value)) {
            return static::interpretFilterValue($value);
        }

        $text = $value;
        Session::replaceLookups($text);
        $text = trim((string)$text);
        if (preg_match('/^\(?\w+\(\)\)?$/', $text)) {
            // a function of the database, such as NOW()
            return static::interpretFilterValue($value);
        }

        try {
            return $this->parent->getSchema()->typecastToNative(static::unquoteFilterValue($text), $column);
        } catch (BadRequestException $ex) {
            return static::interpretFilterValue($value);
        }
    }

    /**
     * The values of a list such as (3,4) or ('north','south').
     *
     * @param mixed  $list
     * @param string $delimiter
     *
     * @return array
     */
    protected static function filterValueList($list, $delimiter = ',')
    {
        if (is_array($list)) {
            return array_values($list);
        }

        $list = (string)$list;
        Session::replaceLookups($list);
        $list = trim((string)$list);
        if ((0 === strpos($list, '(')) && (')' === substr($list, -1))) {
            $list = substr($list, 1, -1);
        }

        return array_map('trim', explode($delimiter, $list));
    }

    /**
     * @param string $value
     *
     * @return string
     */
    protected static function unquoteFilterValue($value)
    {
        $quote = substr($value, 0, 1);

        return ((strlen($value) > 1) && (("'" === $quote) || ('"' === $quote)) && ($quote === substr($value, -1)))
            ? substr($value, 1, -1) : $value;
    }

    /**
     * Whether a value meets a condition of a server-side filter, as it would when the record is read.
     *
     * @param string $operator   In any letter case
     * @param bool   $left_found Whether the record has the field
     * @param mixed  $left       The value of the record
     * @param mixed  $right      The value of the filter; for IN and NOT IN an array or a string such as (3,4)
     * @param bool   $as_text    Compare as text, for text columns
     *
     * @return bool
     * @throws InternalServerErrorException
     */
    public static function compareByOperator($operator, $left_found, $left, $right, $as_text = false)
    {
        $operator = static::normalizeOperator($operator);
        switch ($operator) {
            case DbComparisonOperators::IS_NULL:
                return is_null($left);
            case DbComparisonOperators::IS_NOT_NULL:
                return !is_null($left);
            case DbComparisonOperators::DOES_EXIST:
                return ($left_found);
            case DbComparisonOperators::DOES_NOT_EXIST:
                return (!$left_found);
        }

        $met = null;
        if ($as_text && is_scalar($left) && is_scalar($right)) {
            $left = (string)$left;
            $right = (string)$right;
        }
        $order = ($as_text && is_string($left) && is_string($right)) ? strcmp($left, $right) : null;
        switch ($operator) {
            case DbComparisonOperators::EQ:
                $met = (null === $order) ? ($left == $right) : (0 === $order);
                break;
            case DbComparisonOperators::NE:
                $met = (null === $order) ? ($left != $right) : (0 !== $order);
                break;
            case DbComparisonOperators::GT:
                $met = (null === $order) ? ($left > $right) : ($order > 0);
                break;
            case DbComparisonOperators::LT:
                $met = (null === $order) ? ($left < $right) : ($order < 0);
                break;
            case DbComparisonOperators::GTE:
                $met = (null === $order) ? ($left >= $right) : ($order >= 0);
                break;
            case DbComparisonOperators::LTE:
                $met = (null === $order) ? ($left <= $right) : ($order <= 0);
                break;
            case DbComparisonOperators::LIKE:
            case DbComparisonOperators::STARTS_WITH:
            case DbComparisonOperators::ENDS_WITH:
            case DbComparisonOperators::CONTAINS:
                $met = static::matchesText($operator, $left, (string)$right);
                break;
            case DbComparisonOperators::IN:
                $met = static::isOneOf($right, $left, $as_text);
                break;
            case DbComparisonOperators::NOT_IN:
                $met = !static::isOneOf($right, $left, $as_text);
                break;
            default:
                throw new InternalServerErrorException('Invalid server-side filter configuration detected.');
        }

        if ($left_found && is_null($left) && static::readsLikeSql()) {
            // no comparison with null is met
            return false;
        }

        return $met;
    }

    /**
     * @param mixed $list
     * @param mixed $find
     * @param bool  $as_text
     *
     * @return bool
     */
    protected static function isOneOf($list, $find, $as_text = false)
    {
        $values = is_array($list) ? $list : array_map([static::class, 'interpretFilterValue'],
            static::filterValueList($list));
        foreach ($values as $value) {
            if ($as_text && is_scalar($find) && is_scalar($value)) {
                if ((string)$find === (string)$value) {
                    return true;
                }
            } elseif ($find == $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $operator LIKE, STARTS WITH, ENDS WITH or CONTAINS
     * @param mixed  $value
     * @param string $text
     *
     * @return bool
     */
    protected static function matchesText($operator, $value, $text)
    {
        if (!is_null($value) && !is_scalar($value)) {
            return false;
        }

        $value = (string)$value;
        if (!static::readsLikeSql()) {
            switch ($operator) {
                case DbComparisonOperators::STARTS_WITH:
                    return static::startsWith($value, $text);
                case DbComparisonOperators::ENDS_WITH:
                    return static::endsWith($value, $text);
                case DbComparisonOperators::CONTAINS:
                    return (false !== strpos($value, $text));
            }
        }

        if (in_array($operator, [DbComparisonOperators::ENDS_WITH, DbComparisonOperators::CONTAINS])) {
            $text = '%' . $text;
        }
        if (in_array($operator, [DbComparisonOperators::STARTS_WITH, DbComparisonOperators::CONTAINS])) {
            $text .= '%';
        }

        $pattern = '';
        foreach (preg_split('/(\\\\.|%|_)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            if ('%' === $part) {
                $pattern .= '.*';
            } elseif ('_' === $part) {
                $pattern .= '.';
            } elseif ((2 === strlen($part)) && ('\\' === $part[0])) {
                $pattern .= preg_quote($part[1], '/');
            } else {
                $pattern .= preg_quote($part, '/');
            }
        }

        // values that are not UTF-8 are compared byte by byte
        $flags = (preg_match('//u', $value) && preg_match('//u', $text)) ? 'su' : 's';

        return (1 === preg_match('/\A' . $pattern . '\z/' . $flags, $value));
    }

    /**
     * @param        $list
     * @param        $find
     * @param string $delimiter
     * @param bool   $strict
     *
     * @return bool
     */
    public static function isInList($list, $find, $delimiter = ',', $strict = false)
    {
        return (false !== array_search($find, array_map('trim', explode($delimiter, strtolower($list))), $strict));
    }

    /**
     * @param string            $name
     * @param mixed             $value
     * @param array             $validations
     * @param bool              $for_update
     * @param ColumnSchema|null $field_info
     *
     * @return bool
     * @throws InternalServerErrorException
     * @throws BadRequestException
     */
    protected static function validateFieldValue($name, $value, $validations, $for_update = false, $field_info = null)
    {
        if (is_array($validations)) {
            foreach ($validations as $key => $config) {
                $config = (array)$config;
                $onFail = array_get($config, 'on_fail');
                $throw = true;
                $msg = null;
                if (!empty($onFail)) {
                    if (0 == strcasecmp($onFail, 'ignore_field')) {
                        $throw = false;
                    } else {
                        $msg = $onFail;
                    }
                }

                switch ($key) {
                    case 'api_read_only':
                        if ($throw) {
                            if (empty($msg)) {
                                $msg = "Field '$name' is read only.";
                            }
                            throw new BadRequestException($msg);
                        }

                        return false;
                        break;
                    case 'create_only':
                        if ($for_update) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' can only be set during record creation.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'not_null':
                        if (is_null($value)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value can not be null.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'not_empty':
                        if (!is_null($value) && empty($value)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value can not be empty.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'not_zero':
                        if (!is_null($value) && empty($value)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value can not be empty.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'email':
                        if (!empty($value) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value must be a valid email address.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'url':
                        $sections = (array)array_get($config, 'sections');
                        $flags = 0;
                        foreach ($sections as $format) {
                            switch (strtolower($format)) {
                                case 'path':
                                    $flags &= FILTER_FLAG_PATH_REQUIRED;
                                    break;
                                case 'query':
                                    $flags &= FILTER_FLAG_QUERY_REQUIRED;
                                    break;
                            }
                        }
                        if (!empty($value) && !filter_var($value, FILTER_VALIDATE_URL, $flags)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value must be a valid URL.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'int':
                        $min = array_get($config, 'range.min');
                        $max = array_get($config, 'range.max');
                        $formats = (array)array_get($config, 'formats');

                        $options = [];
                        if (is_int($min)) {
                            $options['min_range'] = $min;
                        }
                        if (is_int($max)) {
                            $options['max_range'] = $max;
                        }
                        $flags = 0;
                        foreach ($formats as $format) {
                            switch (strtolower($format)) {
                                case 'hex':
                                    $flags &= FILTER_FLAG_ALLOW_HEX;
                                    break;
                                case 'octal':
                                    $flags &= FILTER_FLAG_ALLOW_OCTAL;
                                    break;
                            }
                        }
                        $options = ['options' => $options, 'flags' => $flags];
                        if (!is_null($value) && false === filter_var($value, FILTER_VALIDATE_INT, $options)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value is not in the valid range.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'float':
                        $decimal = array_get($config, 'decimal', '.');
                        $options['decimal'] = $decimal;
                        $options = ['options' => $options];
                        if (!is_null($value) && !filter_var($value, FILTER_VALIDATE_FLOAT, $options)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value is not an acceptable float value.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'boolean':
                        if (!is_null($value) && !filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value is not an acceptable boolean value.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'match':
                        $regex = array_get($config, 'regexp');
                        if (empty($regex)) {
                            throw new InternalServerErrorException("Invalid validation configuration: Field '$name' has no 'regexp'.");
                        }

                        $regex = base64_decode($regex);
                        $options = ['regexp' => $regex];
                        if (!empty($value) && !filter_var($value, FILTER_VALIDATE_REGEXP, $options)) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value is invalid.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'picklist':
                        if (is_null($field_info) || empty($values = $field_info->picklist)) {
                            throw new InternalServerErrorException("Invalid validation configuration: Field '$name' has no 'picklist' options in schema settings.");
                        }

                        if (!empty($value) && (false === array_search($value, $values))) {
                            if ($throw) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value is invalid.";
                                }
                                throw new BadRequestException($msg);
                            }

                            return false;
                        }
                        break;
                    case 'multi_picklist':
                        if (is_null($field_info) || empty($values = $field_info->picklist)) {
                            throw new InternalServerErrorException("Invalid validation configuration: Field '$name' has no 'picklist' options in schema settings.");
                        }

                        if (!empty($value)) {
                            $delimiter = array_get($config, 'delimiter', ',');
                            $min = array_get($config, 'min', 1);
                            $max = array_get($config, 'max');
                            $value = static::validateAsArray($value, $delimiter, true);
                            $count = count($value);
                            if ($count < $min) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value does not contain enough selections.";
                                }
                                throw new BadRequestException($msg);
                            }
                            if (!empty($max) && ($count > $max)) {
                                if (empty($msg)) {
                                    $msg = "Field '$name' value contains too many selections.";
                                }
                                throw new BadRequestException($msg);
                            }
                            foreach ($value as $item) {
                                if (false === array_search($item, $values)) {
                                    if ($throw) {
                                        if (empty($msg)) {
                                            $msg = "Field '$name' value is invalid.";
                                        }
                                        throw new BadRequestException($msg);
                                    }

                                    return false;
                                }
                            }
                        }
                        break;
                }
            }
        }

        return true;
    }

    /**
     * @return int
     */
    protected function getMaxRecordsReturnedLimit()
    {
        // some classes define their own default
        $default = defined('static::MAX_RECORDS_RETURNED') ? static::MAX_RECORDS_RETURNED : 1000;

        return $this->getService()->getMaxRecordsLimit($default);
    }

    protected static function findRecordByNameValue($data, $field, $value)
    {
        foreach ($data as $record) {
            if (array_get($record, $field) === $value) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param array        $record
     * @param string|array $include  List of keys to include in the output record
     * @param string|array $id_field Single or list of identifier fields
     *
     * @return array
     */
    protected static function cleanRecord($record = [], $include = '*', $id_field = null)
    {
        if (ApiOptions::FIELDS_ALL !== $include) {
            if (!empty($id_field) && !is_array($id_field)) {
                $id_field = array_map('trim', explode(',', trim($id_field, ',')));
            }
            $id_field = (array)$id_field;

            if (!empty($include) && !is_array($include)) {
                $include = array_map('trim', explode(',', trim($include, ',')));
            }
            $include = (array)$include;

            // make sure we always include identifier fields
            foreach ($id_field as $id) {
                if (false === array_search($id, $include)) {
                    $include[] = $id;
                }
            }

            // glean desired fields from record
            $out = [];
            foreach ($include as $key) {
                $out[$key] = array_get($record, $key);
            }

            return $out;
        }

        return $record;
    }

    /**
     * @param array $records
     * @param mixed $include
     * @param mixed $id_field
     *
     * @return array
     */
    protected static function cleanRecords($records, $include = '*', $id_field = null)
    {
        $out = [];
        foreach ($records as $record) {
            $out[] = static::cleanRecord($record, $include, $id_field);
        }

        return $out;
    }

    /**
     * @param array $records
     * @param       $ids_info
     * @param null  $extras
     * @param bool  $on_create
     * @param bool  $remove
     *
     * @internal param string $id_field
     * @internal param bool $include_field
     *
     * @return array
     */
    protected function recordsAsIds($records, $ids_info, $extras = null, $on_create = false, $remove = false)
    {
        $out = [];
        if (!empty($records)) {
            foreach ($records as $record) {
                $out[] = $this->checkForIds($record, $ids_info, $extras, $on_create, $remove);
            }
        }

        return $out;
    }

    /**
     * @param array  $record
     * @param string $id_field
     * @param bool   $include_field
     * @param bool   $remove
     *
     * @throws BadRequestException
     * @return array
     */
    protected static function recordAsId(&$record, $id_field = null, $include_field = false, $remove = false)
    {
        if (empty($id_field)) {
            return [];
        }

        if (!is_array($id_field)) {
            $id_field = array_map('trim', explode(',', trim($id_field, ',')));
        }

        if (count($id_field) > 1) {
            $ids = [];
            foreach ($id_field as $field) {
                $id = array_get($record, $field);
                if ($remove) {
                    unset($record[$field]);
                }
                if (empty($id)) {
                    throw new BadRequestException("Identifying field '$field' can not be empty for record.");
                }
                $ids[$field] = $id;
            }

            return $ids;
        } else {
            $field = $id_field[0];
            $id = array_get($record, $field);
            if ($remove) {
                unset($record[$field]);
            }
            if (is_null($id)) {
                throw new BadRequestException("Identifying field '$field' can not be empty for record.");
            }

            return ($include_field) ? [$field => $id] : $id;
        }
    }

    /**
     * @param        $ids
     * @param string $id_field
     * @param bool   $field_included
     *
     * @return array
     */
    protected static function idsAsRecords($ids, $id_field, $field_included = false)
    {
        if (empty($id_field)) {
            return [];
        }

        if (!is_array($id_field)) {
            $id_field = array_map('trim', explode(',', trim($id_field, ',')));
        }

        $out = [];
        foreach ($ids as $id) {
            $ids = [];
            if ((count($id_field) > 1) && (count($id) > 1)) {
                foreach ($id_field as $index => $field) {
                    $search = ($field_included) ? $field : $index;
                    $ids[$field] = array_get($id, $search);
                }
            } else {
                $field = $id_field[0];
                $ids[$field] = $id;
            }

            $out[] = $ids;
        }

        return $out;
    }

    /**
     * @param array        $record
     * @param string|array $id_field
     */
    protected static function removeIds(&$record, $id_field)
    {
        if (!empty($id_field)) {

            if (!is_array($id_field)) {
                $id_field = array_map('trim', explode(',', trim($id_field, ',')));
            }

            foreach ($id_field as $name) {
                unset($record[$name]);
            }
        }
    }

    /**
     * @param      $record
     * @param null $id_field
     *
     * @return bool
     */
    protected static function containsIdFields($record, $id_field = null)
    {
        if (empty($id_field)) {
            return false;
        }

        if (!is_array($id_field)) {
            $id_field = array_map('trim', explode(',', trim($id_field, ',')));
        }

        foreach ($id_field as $field) {
            $temp = array_get($record, $field);
            if (empty($temp)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param        $fields
     * @param string $id_field
     *
     * @return bool
     * @throws BadRequestException
     */
    protected static function requireMoreFields($fields, $id_field = null)
    {
        if ((ApiOptions::FIELDS_ALL == $fields) || empty($id_field)) {
            return true;
        }

        if (false === $fields = static::validateAsArray($fields, ',')) {
            return false;
        }

        if (!is_array($id_field)) {
            $id_field = array_map('trim', explode(',', trim($id_field, ',')));
        }

        foreach ($id_field as $key => $name) {
            if (false !== array_search($name, $fields)) {
                unset($fields[$key]);
            }
        }

        return !empty($fields);
    }

    /**
     * @param        $first_array
     * @param        $second_array
     * @param string $id_field
     *
     * @return mixed
     */
    protected static function recordArrayMerge($first_array, $second_array, $id_field = null)
    {
        if (empty($id_field)) {
            return [];
        }

        foreach ($first_array as $key => $first) {
            $firstId = array_get($first, $id_field);
            foreach ($second_array as $second) {
                $secondId = array_get($second, $id_field);
                if ($firstId == $secondId) {
                    $first_array[$key] = array_merge($first, $second);
                }
            }
        }

        return $first_array;
    }

    public static function padOperator($operator)
    {
        if (ctype_alpha($operator)) {
            if (DbComparisonOperators::requiresNoValue($operator)) {
                return ' ' . $operator;
            }

            return ' ' . $operator . ' ';
        }

        return $operator;
    }

    public static function localizeOperator($operator)
    {
        switch ($operator) {
            // Logical
            case DbLogicalOperators::AND_SYM:
                return DbLogicalOperators::AND_STR;
            case DbLogicalOperators::OR_SYM:
                return DbLogicalOperators::OR_STR;
            // Comparison
            case DbComparisonOperators::EQ_STR:
                return DbComparisonOperators::EQ;
            case DbComparisonOperators::NE_STR:
                return DbComparisonOperators::NE;
            case DbComparisonOperators::NE_2:
                return DbComparisonOperators::NE;
            case DbComparisonOperators::GT_STR:
                return DbComparisonOperators::GT;
            case DbComparisonOperators::GTE_STR:
                return DbComparisonOperators::GTE;
            case DbComparisonOperators::LT_STR:
                return DbComparisonOperators::LT;
            case DbComparisonOperators::LTE_STR:
                return DbComparisonOperators::LTE;
            // Value-Modifying Operators
            case DbComparisonOperators::CONTAINS:
            case DbComparisonOperators::STARTS_WITH:
            case DbComparisonOperators::ENDS_WITH:
                return DbComparisonOperators::LIKE;
            default:
                return $operator;
        }
    }

    public static function modifyValueByOperator($operator, &$value)
    {
        switch ($operator) {
            // Value-Modifying Operators
            case DbComparisonOperators::CONTAINS:
                $value = '%' . $value . '%';
                break;
            case DbComparisonOperators::STARTS_WITH:
                $value = $value . '%';
                break;
            case DbComparisonOperators::ENDS_WITH:
                $value = '%' . $value;
                break;
        }
    }

    /**
     * @param $value
     *
     * @return bool|int|null|string
     */
    public static function interpretFilterValue($value)
    {
        // all other data types besides strings, just return
        if (!is_string($value) || empty($value)) {
            return $value;
        }

        $end = strlen($value) - 1;
        // filter string values should be wrapped in matching quotes
        if (((0 === strpos($value, '"')) && ($end === strrpos($value, '"'))) ||
            ((0 === strpos($value, "'")) && ($end === strrpos($value, "'")))
        ) {
            return substr($value, 1, $end - 1);
        }

        // check for boolean or null values
        switch (strtolower($value)) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
        }

        if (is_numeric($value)) {
            return $value + 0; // trick to get int or float
        }

        // the rest should be lookup keys, or plain strings
        Session::replaceLookups($value);

        return $value;
    }

    /**
     * @param array $record
     *
     * @return array
     */
    public static function interpretRecordValues($record)
    {
        if (!is_array($record) || empty($record)) {
            return $record;
        }

        foreach ($record as $field => $value) {
            Session::replaceLookups($value);
            $record[$field] = $value;
        }

        return $record;
    }

    public static function addToFields(&$fields, $new_field)
    {
        if (!empty($fields) && (ApiOptions::FIELDS_ALL !== $fields)) {
            if (is_string($fields) &&
                (false === strpos(',' . $fields . ',', ',' . str_replace(' ', '', $new_field) . ','))
            ) {
                $fields .= ',' . $new_field;

                return true;
            } elseif (is_array($fields) && !in_array($new_field, $fields)) {
                $fields[] = $new_field;

                return true;
            }
        }

        return false;
    }

    /**
     * @param $haystack
     * @param $needle
     *
     * @return bool
     */
    public static function startsWith($haystack, $needle)
    {
        return (substr($haystack, 0, strlen($needle)) === $needle);
    }

    /**
     * @param $haystack
     * @param $needle
     *
     * @return bool
     */
    public static function endsWith($haystack, $needle)
    {
        return (substr($haystack, -strlen($needle)) === $needle);
    }

    /**
     * @param bool $refresh
     * @return array
     * @throws \Exception
     */
    public function getGraphQLSchema($refresh = false)
    {
        // Return empty schema if GraphQL is not available
        if (!interface_exists('DreamFactory\Core\GraphQL\Contracts\GraphQLHandlerInterface')) {
            return ['query' => [], 'mutation' => [], 'types' => []];
        }

        $service = $this->getServiceName();

        $queries = [];
        $tName = 'db_table';
        $qName = $this->formOperationName(Verbs::GET);
        $queries[$qName] = new TableDescribeQuery([
            'name'     => $qName,
            'type'     => $tName,
            'service'  => $service,
            'resource' => '_table',
            'args'     => [
                'name' => ['name' => 'name', 'type' => Type::STRING . '!'],
            ],
        ]);
        $qName = $this->formOperationName(Verbs::GET, null, true);
        $queries[$qName] = new ServiceMultiResourceQuery([
            'name'     => $qName,
            'type'     => $tName,
            'service'  => $service,
            'resource' => '_table',
            'args'     => [
                'ids'    => ['name' => 'ids', 'type' => '[' . Type::STRING . ']'],
                'schema' => ['name' => 'schema', 'type' => Type::STRING],
            ],
        ]);
        $qName = $qName . 'Names';
        $queries[$qName] = new ServiceResourceListQuery([
            'name'     => $qName,
            'service'  => $service,
            'resource' => '_table',
            'args'     => [
                'schema' => ['name' => 'schema', 'type' => Type::STRING],
            ],
        ]);
        $mutations = [];
        $types = [
            $tName => new BaseType(TableSchema::getSchema())
        ];

        $result = $this->parent->getTableNames();
        foreach ($result as $tableSchema) {
            if (!$tableSchema->discoveryCompleted) {
                $tableSchema = $this->parent->getTableSchema($tableSchema->getName());
            }
            $name = $tableSchema->getName(true);
            $name = str_replace([' ', '-', '.'], '_', $name);
            $tName = $service . '_table_' . $name;
            $types[$tName] = new BaseType([
                'name'        => $tName,
                'description' => $tableSchema->description,
                'schema'      => $tableSchema
            ]);
            $tiName = $service . '_table_' . $name . '_input';
            $types[$tiName] = new BaseType([
                'name'        => $tiName,
                'description' => $tableSchema->description,
                'schema'      => $tableSchema,
                'for_input'   => true,
            ]);

            $qName = $this->formOperationName(Verbs::GET, $name, true);
            $queries[$qName] = new TableQuery([
                'service' => $service,
                'name'    => $qName,
                'schema'  => $tableSchema,
            ]);
            $qName = $this->formOperationName(Verbs::GET, $name);
            $queries[$qName] = new TableRecordQuery([
                'service' => $service,
                'name'    => $qName,
                'schema'  => $tableSchema,
            ]);

            foreach ([Verbs::POST, Verbs::PUT, Verbs::PATCH, Verbs::DELETE] as $verb) {
                $qName = $this->formOperationName($verb, $name, true);
                $mutations[$qName] = new TableMutation([
                    'service' => $service,
                    'name'    => $qName,
                    'schema'  => $tableSchema,
                    'verb'    => $verb,
                ]);
                $qName = $this->formOperationName($verb, $name);
                $mutations[$qName] = new TableRecordMutation([
                    'service' => $service,
                    'name'    => $qName,
                    'schema'  => $tableSchema,
                    'verb'    => $verb,
                ]);
            }
        }

        return ['query' => $queries, 'mutation' => $mutations, 'types' => $types];
    }

    protected function getApiDocPaths()
    {
        $resourceName = strtolower($this->name);
        $class = trim(strrchr(static::class, '\\'), '\\');
        $pluralClass = str_plural($class);
        $path = '/' . $resourceName;

        $wrapper = ResourcesWrapper::getWrapper();

        $paths = [
            $path                        => [
                'get' => [
                    'summary'     => 'Retrieve one or more ' . $pluralClass . '.',
                    'description' =>
                        'Use the \'ids\' parameter to limit records that are returned. ' .
                        'By default, all records up to the maximum are returned. ' .
                        'Use the \'fields\' parameters to limit properties returned for each record. ' .
                        'By default, all fields are returned for each record.',
                    'operationId' => $this->formOperationName(Verbs::GET, null, true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::IDS),
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/TableSchemas']
                    ],
                ],
            ],
            $path . '/{table_name}'      => [
                'parameters' => [
                    [
                        'name'        => 'table_name',
                        'description' => 'Name of the table to perform operations on.',
                        'schema'      => ['type' => 'string'],
                        'in'          => 'path',
                        'required'    => true,
                    ],
                ],
                'get'        => [
                    'summary'     => 'Retrieve one or more records.',
                    'description' =>
                        'Set the **filter** parameter to a SQL WHERE clause (optional native filter accepted in some scenarios) ' .
                        'to limit records returned or leave it blank to return all records up to the maximum limit. ' .
                        'Set the **limit** parameter with or without a filter to return a specific amount of records. ' .
                        'Use the **offset** parameter along with the **limit** parameter to page through sets of records. ' .
                        'Set the **order** parameter to SQL ORDER_BY clause containing field and optional direction (field_name [ASC|DESC]) to order the returned records. ' .
                        'Alternatively, to send the **filter** with or without **params** as posted data, ' .
                        'use the getRecordsByPost() POST request and post a filter with or without params.' .
                        'Pass the identifying field values as a comma-separated list in the **ids** parameter. ' .
                        'Use the **id_field** and **id_type** parameters to override or specify detail for identifying fields where applicable. ' .
                        'Alternatively, to send the **ids** as posted data, use the getRecordsByPost() POST request. ' .
                        'Use the **fields** parameter to limit properties returned for each record. ' .
                        'By default, all fields are returned for all records. ',
                    'operationId' => $this->formOperationName(Verbs::GET, 'Record', true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::FILTER),
                        ApiOptions::documentOption(ApiOptions::LIMIT),
                        ApiOptions::documentOption(ApiOptions::OFFSET),
                        ApiOptions::documentOption(ApiOptions::ORDER),
                        ApiOptions::documentOption(ApiOptions::GROUP),
                        ApiOptions::documentOption(ApiOptions::COUNT_ONLY),
                        ApiOptions::documentOption(ApiOptions::INCLUDE_COUNT),
                        ApiOptions::documentOption(ApiOptions::INCLUDE_SCHEMA),
                        ApiOptions::documentOption(ApiOptions::IDS),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                        ApiOptions::documentOption(ApiOptions::CONTINUES),
                        ApiOptions::documentOption(ApiOptions::ROLLBACK),
                        ApiOptions::documentOption(ApiOptions::FILE),
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordsResponse']
                    ],
                ],
                'post'       => [
                    'summary'     => 'Create one or more records.',
                    'description' => 'Posted data should be an array of records wrapped in a **record** element. ' .
                        'By default, only the id property of the record is returned on success. ' .
                        'Use **fields** parameter to return more info.',
                    'operationId' => $this->formOperationName(Verbs::POST, 'Record', true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                        ApiOptions::documentOption(ApiOptions::CONTINUES),
                        ApiOptions::documentOption(ApiOptions::ROLLBACK),
                        [
                            'name'        => 'X-HTTP-METHOD',
                            'description' => 'Override request using POST to tunnel other http request, such as DELETE or GET passing a payload.',
                            'schema'      => ['type' => 'string', 'enum' => ['GET', 'PUT', 'PATCH', 'DELETE']],
                            'in'          => 'header',
                        ],
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordsRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordsResponse']
                    ],
                ],
                'put'        => [
                    'summary'     => 'Update (replace) one or more records.',
                    'description' => 'Post data should be an array of records wrapped in a **' .
                        $wrapper .
                        '** tag. ' .
                        'If ids or filter is used, posted body should be a single record with name-value pairs ' .
                        'to update, wrapped in a **' .
                        $wrapper .
                        '** tag. ' .
                        'Ids can be included via URL parameter or included in the posted body. ' .
                        'Filter can be included via URL parameter or included in the posted body. ' .
                        'By default, only the id property of the record is returned on success. ' .
                        'Use **fields** parameter to return more info.',
                    'operationId' => $this->formOperationName(Verbs::PUT, 'Record', true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::IDS),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                        ApiOptions::documentOption(ApiOptions::CONTINUES),
                        ApiOptions::documentOption(ApiOptions::ROLLBACK),
                        ApiOptions::documentOption(ApiOptions::FILTER),
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordsRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordsResponse']
                    ],
                ],
                'patch'      => [
                    'summary'     => 'Update (patch) one or more records.',
                    'description' => 'Post data should be an array of records containing at least the identifying fields for each record. ' .
                        'Posted body should be a single record with name-value pairs to update wrapped in a **record** tag. ' .
                        'Ids can be included via URL parameter or included in the posted body. ' .
                        'Filter can be included via URL parameter or included in the posted body. ' .
                        'By default, only the id property of the record is returned on success. ' .
                        'Use **fields** parameter to return more info.',
                    'operationId' => $this->formOperationName(Verbs::PATCH, 'Record', true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::IDS),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                        ApiOptions::documentOption(ApiOptions::CONTINUES),
                        ApiOptions::documentOption(ApiOptions::ROLLBACK),
                        ApiOptions::documentOption(ApiOptions::FILTER),
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordsRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordsResponse']
                    ],
                ],
                'delete'     => [
                    'summary'     => 'Delete one or more records.',
                    'description' => 'Set the **ids** parameter to a list of record identifying (primary key) values to delete specific records. ' .
                        'Alternatively, to delete records by a large list of ids, pass the ids in the **body**. ' .
                        'By default, only the id property of the record is returned on success, use **fields** to return more info. ' .
                        'Set the **filter** parameter to a SQL WHERE clause to delete specific records, ' .
                        'otherwise set **force** to true to clear the table. ' .
                        'Alternatively, to delete by a complicated filter or to use parameter replacement, pass the filter with or without params as the **body**. ' .
                        'By default, only the id property of the record is returned on success, use **fields** to return more info. ' .
                        'Set the **body** to an array of records, minimally including the identifying fields, to delete specific records. ' .
                        'By default, only the id property of the record is returned on success, use **fields** to return more info. ',
                    'operationId' => $this->formOperationName(Verbs::DELETE, 'Record', true),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::IDS),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                        ApiOptions::documentOption(ApiOptions::CONTINUES),
                        ApiOptions::documentOption(ApiOptions::ROLLBACK),
                        ApiOptions::documentOption(ApiOptions::FILTER),
                        ApiOptions::documentOption(ApiOptions::FORCE),
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordsRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordsResponse']
                    ],
                ],
            ],
            $path . '/{table_name}/{id}' => [
                'parameters' => [
                    [
                        'name'        => 'id',
                        'description' => 'Identifier of the record to retrieve.',
                        'schema'      => ['type' => 'string'],
                        'in'          => 'path',
                        'required'    => true,
                    ],
                    [
                        'name'        => 'table_name',
                        'description' => 'Name of the table to perform operations on.',
                        'schema'      => ['type' => 'string'],
                        'in'          => 'path',
                        'required'    => true,
                    ],
                ],
                'get'        => [
                    'summary'     => 'Retrieve one record by identifier.',
                    'description' => 'Use the **fields** parameter to limit properties that are returned. ' .
                        'By default, all fields are returned.',
                    'operationId' => $this->formOperationName(Verbs::GET, 'Record'),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordResponse']
                    ],
                ],
                'put'        => [
                    'summary'     => 'Replace the content of one record by identifier.',
                    'description' => 'Post data should be an array of fields for a single record. ' .
                        'Use the **fields** parameter to return more properties. By default, the id is returned.',
                    'operationId' => $this->formOperationName(Verbs::PUT, 'Record'),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordResponse']
                    ],
                ],
                'patch'      => [
                    'summary'     => 'Update (patch) one record by identifier.',
                    'description' => 'Post data should be an array of fields for a single record. ' .
                        'Use the **fields** parameter to return more properties. By default, the id is returned.',
                    'operationId' => $this->formOperationName(Verbs::PATCH, 'Record'),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/RecordRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordResponse']
                    ],
                ],
                'delete'     => [
                    'summary'     => 'Delete one record by identifier.',
                    'description' => 'Use the **fields** parameter to return more deleted properties. By default, the id is returned.',
                    'operationId' => $this->formOperationName(Verbs::DELETE, 'Record'),
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::FIELDS),
                        ApiOptions::documentOption(ApiOptions::RELATED),
                        ApiOptions::documentOption(ApiOptions::ID_FIELD),
                        ApiOptions::documentOption(ApiOptions::ID_TYPE),
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/RecordResponse']
                    ],
                ],
            ],
        ];

        return $paths;
    }

    protected function getApiDocRequests()
    {
        $add = [
            'RecordsRequest' => [
                'description' => 'Records Request',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/RecordsRequest']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/RecordsRequest']
                    ],
                ],
            ],
            'RecordRequest'  => [
                'description' => 'Record Request',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/RecordRequest']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/RecordRequest']
                    ],
                ],
            ],
        ];

        return array_merge(parent::getApiDocRequests(), $add);
    }

    protected function getApiDocSchemas()
    {
        $wrapper = ResourcesWrapper::getWrapper();
        $commonProperties = [
            'id' => [
                'type'        => 'integer',
                'format'      => 'int32',
                'description' => 'Sample identifier of this record.',
            ],
        ];

        $add = [
            'RecordRequest'   => [
                'type'       => 'object',
                'properties' =>
                    $commonProperties
            ],
            'RecordsRequest'  => [
                'type'       => 'object',
                'properties' => [
                    $wrapper           => [
                        'type'        => 'array',
                        'description' => 'Array of records.',
                        'items'       => [
                            '$ref' => '#/components/schemas/RecordRequest',
                        ],
                    ],
                    ApiOptions::IDS    => [
                        'type'        => 'array',
                        'description' => 'Array of record identifiers.',
                        'items'       => [
                            'type'   => 'integer',
                            'format' => 'int32',
                        ],
                    ],
                    ApiOptions::FILTER => [
                        'type'        => 'string',
                        'description' => 'SQL or native filter to determine records where modifications will be applied.',
                    ],
                    ApiOptions::PARAMS => [
                        'type'        => 'array',
                        'description' => 'Array of name-value pairs, used for parameter replacement on filters.',
                        'items'       => [
                            'type' => 'string',
                        ],
                    ],
                ],
            ],
            'RecordResponse'  => [
                'type'       => 'object',
                'properties' => $commonProperties
            ],
            'RecordsResponse' => [
                'type'       => 'object',
                'properties' => [
                    $wrapper => [
                        'type'        => 'array',
                        'description' => 'Array of system user records.',
                        'items'       => [
                            '$ref' => '#/components/schemas/RecordResponse',
                        ],
                    ],
                    'meta'   => [
                        '$ref' => '#/components/schemas/Metadata',
                    ],
                ],
            ],
            'Metadata'        => [
                'type'       => 'object',
                'properties' => [
                    'schema' => [
                        'type'        => 'array',
                        'description' => 'Array of table schema.',
                        'items'       => [
                            'type' => 'string',
                        ],
                    ],
                    'count'  => [
                        'type'        => 'integer',
                        'format'      => 'int32',
                        'description' => 'Record count returned for GET requests.',
                    ],
                ],
            ]
        ];

        return array_merge(parent::getApiDocSchemas(), $add);
    }

    protected function getApiDocResponses()
    {
        $add = [
            'RecordsResponse' => [
                'description' => 'Records Response',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/RecordsResponse']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/RecordsResponse']
                    ],
                ],
            ],
            'RecordResponse'  => [
                'description' => 'Record Response',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/RecordResponse']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/RecordResponse']
                    ],
                ],
            ],
        ];

        return array_merge(parent::getApiDocResponses(), $add);
    }
}