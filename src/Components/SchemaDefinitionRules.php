<?php

namespace DreamFactory\Core\Database\Components;

use DreamFactory\Core\Exceptions\BadRequestException;

/**
 * Rules for table and field definitions sent to a database service's _schema resource.
 *
 * Every caller:
 *  - New table, field and reference names are made of letters, digits, spaces and the characters _ $ # -,
 *    and do not start or end with a space. A table name may carry one schema prefix ("schema.table") naming a
 *    schema the service lists. Existing tables and fields named as reference targets keep their names.
 *  - Foreign key actions are one of CASCADE, SET NULL, SET DEFAULT, RESTRICT and NO ACTION.
 *  - Table options are option settings, not queries.
 *
 * Callers that are not system administrators (unless df.db_schema.sql_admin_only is false):
 *  - No 'sql' column definitions and no db_function changes.
 *  - Types are type names with numeric or quoted-literal arguments, such as varchar(255) or decimal(10,2).
 *  - Lengths, precision and scale are whole numbers.
 *  - Defaults are literal values, or one of the common date, time and id functions.
 *  - Table options are NAME=value settings from TABLE_OPTIONS, and ENGINE is one of TABLE_ENGINES.
 */
class SchemaDefinitionRules
{
    /** Characters allowed in a table, field or schema name, which does not start or end with a space. */
    const NAME_PATTERN = '/^(?! )[\p{L}\p{M}\p{N}_$# -]+(?<! )$/u';

    /** Foreign key actions accepted for ref_on_delete and ref_on_update. */
    const REFERENCE_ACTIONS = ['CASCADE', 'SET NULL', 'SET DEFAULT', 'RESTRICT', 'NO ACTION'];

    /** Functions accepted as default expressions from callers that are not system administrators. */
    const DEFAULT_FUNCTIONS = [
        'CURRENT_TIMESTAMP',
        'CURRENT_DATE',
        'CURRENT_TIME',
        'LOCALTIME',
        'LOCALTIMESTAMP',
        'NOW',
        'SYSDATE',
        'SYSTIMESTAMP',
        'SYSDATETIME',
        'SYSUTCDATETIME',
        'GETDATE',
        'GETUTCDATE',
        'UTC_TIMESTAMP',
        'UTC_DATE',
        'UTC_TIME',
        'UUID',
        'NEWID',
        'NEWSEQUENTIALID',
        'GEN_RANDOM_UUID',
        'UUID_GENERATE_V4',
    ];

    /** Words that make a table options string a query. */
    const QUERY_WORDS = ['SELECT', 'FROM', 'AS', 'LIKE', 'UNION', 'TABLE'];

    const NUMBER_KEYS = ['length', 'size', 'precision', 'scale', 'decimals'];

    /** Words that start a column clause, not part of a type name. */
    const CLAUSE_WORDS = ['AS', 'GENERATED', 'REFERENCES', 'CHECK', 'DEFAULT', 'CONSTRAINT', 'COMMENT', 'ON'];

    /** Table option names accepted from callers that are not system administrators. */
    const TABLE_OPTIONS = [
        'ENGINE',
        'CHARSET',
        'CHARACTER SET',
        'COLLATE',
        'COMMENT',
        'AUTO_INCREMENT',
        'ROW_FORMAT',
        'KEY_BLOCK_SIZE',
        'STATS_PERSISTENT',
        'STATS_AUTO_RECALC',
        'STATS_SAMPLE_PAGES',
        'CHECKSUM',
        'PACK_KEYS',
        'AVG_ROW_LENGTH',
        'MAX_ROWS',
        'MIN_ROWS',
        'DELAY_KEY_WRITE',
        'COMPRESSION',
        'PAGE_CHECKSUM',
        'TRANSACTIONAL',
    ];

    /** Storage engines accepted in ENGINE= from callers that are not system administrators. */
    const TABLE_ENGINES = ['InnoDB', 'MyISAM', 'MEMORY', 'HEAP', 'ARCHIVE', 'Aria'];

    /**
     * @param string $name
     * @param string $what for messages, e.g. "Field"
     *
     * @throws BadRequestException
     */
    public static function checkName($name, $what = 'Field')
    {
        if (!is_string($name) || (1 !== preg_match(static::NAME_PATTERN, $name))) {
            throw new BadRequestException(
                "$what name '" . static::display($name) . "' can contain letters, digits, spaces and the characters _ $ # -."
            );
        }
    }

    /**
     * @param string        $name
     * @param string[]|null $schemas schemas the service lists, for a "schema.table" name
     * @param string        $what
     *
     * @throws BadRequestException
     */
    public static function checkTableName($name, $schemas = null, $what = 'Table')
    {
        static::checkSchemaPrefix($name, $schemas, $what);
        foreach (explode('.', $name) as $part) {
            static::checkName($part, $what);
        }
    }

    /**
     * Checks that a table name has at most one schema prefix, and that the prefix names a schema the service lists.
     *
     * @param string        $name
     * @param string[]|null $schemas schemas the service lists
     * @param string        $what
     *
     * @throws BadRequestException
     */
    public static function checkSchemaPrefix($name, $schemas = null, $what = 'Table')
    {
        if (!is_string($name)) {
            static::checkName($name, $what);
        }
        $parts = explode('.', $name);
        if (count($parts) > 2) {
            throw new BadRequestException(
                "$what name '" . static::display($name) . "' can have one schema prefix, as in schema.table."
            );
        }
        if (2 === count($parts)) {
            $found = false;
            foreach ((array)$schemas as $schema) {
                if (0 === strcasecmp((string)$schema, $parts[0])) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new BadRequestException(
                    "$what name '" . static::display($name) . "' has a schema prefix that is not a schema of this service."
                );
            }
        }
    }

    /**
     * @param mixed $action ref_on_delete or ref_on_update value
     *
     * @return string|null the action in upper case, or null when empty
     * @throws BadRequestException
     */
    public static function referenceAction($action)
    {
        if (null === $action || '' === $action) {
            return null;
        }
        if (is_string($action)) {
            $normal = strtoupper(trim(preg_replace('/[\s_]+/', ' ', $action)));
            if (in_array($normal, static::REFERENCE_ACTIONS, true)) {
                return $normal;
            }
        }

        throw new BadRequestException(
            "Foreign key action '" . static::display($action) . "' is not one of " .
            implode(', ', static::REFERENCE_ACTIONS) . '.'
        );
    }

    /**
     * Table options for every caller: option settings such as ENGINE=InnoDB or COMMENT='text'.
     *
     * @param string $options
     *
     * @throws BadRequestException
     */
    public static function checkTableOptions($options)
    {
        if (!is_string($options)) {
            throw new BadRequestException('Table options must be a string.');
        }
        $words = static::withoutQuotedText($options);
        if (1 === preg_match('/\b(' . implode('|', static::QUERY_WORDS) . ')\b/i', $words, $match)) {
            throw new BadRequestException(
                "Table options are option settings such as ENGINE=InnoDB; '" . strtoupper($match[1]) .
                "' is not accepted."
            );
        }
    }

    /**
     * Table options for callers that are not system administrators: NAME=value settings, separated by spaces or
     * commas, where the name is one of TABLE_OPTIONS and the value is a word, a number or a single-quoted text.
     * ENGINE is one of TABLE_ENGINES.
     *
     * @param string $options
     *
     * @throws BadRequestException
     */
    public static function checkPlainTableOptions($options)
    {
        static::checkTableOptions($options);
        $value = "[A-Za-z0-9_.+\-]+|'(?:[^'\\\\]|'')*'";
        $setting = "/\G\s*(?:DEFAULT\s+)?([A-Za-z_]+(?:\s+[A-Za-z_]+)?)\s*=\s*($value)\s*,?/";
        $settings = [];
        $offset = 0;
        while (1 === preg_match($setting, $options, $match, 0, $offset)) {
            $settings[] = $match;
            $offset += strlen($match[0]);
        }
        if (empty($settings) || ('' !== trim(substr($options, $offset)))) {
            throw new BadRequestException(
                "Table options are NAME=value settings, such as ENGINE=InnoDB COMMENT='text'."
            );
        }

        $adminOnly = ' is set by system administrators.' .
            ' Set DF_DB_SCHEMA_SQL_ADMIN_ONLY=false to accept it from other users whose role allows schema changes.';
        foreach ($settings as $match) {
            $optionName = strtoupper(preg_replace('/\s+/', ' ', $match[1]));
            if (!in_array($optionName, static::TABLE_OPTIONS, true)) {
                throw new BadRequestException("Table option '" . static::display($optionName) . "'" . $adminOnly);
            }
            if ('ENGINE' === $optionName) {
                $engine = trim($match[2], "'");
                $known = false;
                foreach (static::TABLE_ENGINES as $allowed) {
                    if (0 === strcasecmp($allowed, $engine)) {
                        $known = true;
                        break;
                    }
                }
                if (!$known) {
                    throw new BadRequestException("Table engine '" . static::display($engine) . "'" . $adminOnly);
                }
            }
        }
    }

    /**
     * Checks the parts of a field definition that become SQL text, for callers that are not system administrators.
     * Values equal to the existing column's values are accepted as they are.
     *
     * @param array $field   field definition, keys in snake case
     * @param mixed $old     existing ColumnSchema, or null for a new field
     *
     * @throws BadRequestException
     */
    public static function checkFieldSqlText(array $field, $old = null)
    {
        $name = static::display(array_get($field, 'name'));
        $setting = ' Set DF_DB_SCHEMA_SQL_ADMIN_ONLY=false to accept it from other users whose role allows schema changes.';

        if (!empty(array_get($field, 'sql'))) {
            throw new BadRequestException(
                "Field '$name': an 'sql' definition is accepted from system administrators." . $setting
            );
        }

        if (array_key_exists('db_function', $field) && !empty($field['db_function'])) {
            $oldFunction = $old ? (array)$old->dbFunction : [];
            if (json_encode((array)$field['db_function']) !== json_encode($oldFunction)) {
                throw new BadRequestException(
                    "Field '$name': db_function is set by system administrators." . $setting
                );
            }
        }

        // type and db_type become the column type, see Schema::getColumnType() and buildColumnDefinition()
        foreach (['type', 'db_type'] as $key) {
            $type = array_get($field, $key);
            if (null === $type || '' === $type) {
                continue;
            }
            if (!is_string($type)) {
                throw new BadRequestException("Field '$name': $key must be a string.");
            }
            $type = trim($type);
            $unchanged = $old && ((0 === strcasecmp($type, (string)$old->dbType)) ||
                    (('type' === $key) && (0 === strcasecmp($type, (string)$old->type))));
            if (!$unchanged && !static::isPlainType($type)) {
                throw new BadRequestException(
                    "Field '$name': $key '" . static::display($type) .
                    "' can be a type name with numeric or quoted arguments, such as varchar(255) or decimal(10,2)."
                );
            }
        }

        $extras = array_get($field, 'type_extras');
        if (null !== $extras && '' !== $extras &&
            (!is_string($extras) || (1 !== preg_match('/^\(\s*(?:\d+|max)(?:\s*,\s*\d+)?\s*\)$/i', $extras)))
        ) {
            throw new BadRequestException(
                "Field '$name': type_extras can be a size such as (255) or (10,2)."
            );
        }

        foreach (static::NUMBER_KEYS as $key) {
            $value = array_get($field, $key);
            if (null === $value || '' === $value || is_int($value)) {
                continue;
            }
            if (is_string($value) && (1 === preg_match('/^(?:\d+|max)$/i', trim($value)))) {
                continue;
            }
            if (is_float($value) && (floor($value) == $value) && ($value >= 0)) {
                continue;
            }
            throw new BadRequestException("Field '$name': $key must be a whole number.");
        }

        if (array_key_exists('default', $field)) {
            $default = $field['default'];
            $text = is_array($default) ? array_get($default, 'expression') : $default;
            if (is_string($text) && ('' !== $text)) {
                $oldDefault = $old ? $old->defaultValue : null;
                $oldText = is_array($oldDefault) ? array_get($oldDefault, 'expression') : $oldDefault;
                $unchanged = $old && is_scalar($oldText) && ((string)$oldText === $text);
                $plain = is_array($default) ? static::isDefaultFunction($text) : static::isPlainDefault($text);
                if (!$unchanged && !$plain) {
                    throw new BadRequestException(
                        "Field '$name': default '" . static::display($text) .
                        "' can be a literal value, or a function such as CURRENT_TIMESTAMP." . $setting
                    );
                }
            } elseif (is_array($default) && (null !== $text) && !is_scalar($text)) {
                throw new BadRequestException("Field '$name': default expression must be a string.");
            }
        }
    }

    /**
     * A type name with numeric or quoted-literal arguments, e.g. varchar(255), decimal(10,2), enum('a','b'),
     * double precision, timestamp(6) with time zone, nvarchar(max), integer[]. Words from CLAUSE_WORDS are not
     * part of a type name.
     *
     * @param string $type
     *
     * @return bool
     */
    public static function isPlainType($type)
    {
        $arg = "(?:\d+|max|'(?:[^'\\\\]|'')*')";
        $args = "\(\s*$arg(?:\s*,\s*$arg)*\s*\)";
        $word = '[A-Za-z][A-Za-z0-9_]*';

        if (1 !== preg_match("/^$word(?:\s*$args|\s+$word)*(?:\[\d*\])*$/i", $type)) {
            return false;
        }

        $clause = '/\b(?:' . implode('|', static::CLAUSE_WORDS) . ')\b/i';

        return 1 !== preg_match($clause, static::withoutQuotedText($type));
    }

    /**
     * A function accepted as a default expression, e.g. CURRENT_TIMESTAMP, NOW(), CURRENT_TIMESTAMP(6)
     * ON UPDATE CURRENT_TIMESTAMP(6), or a literal value.
     *
     * @param string $expression
     *
     * @return bool
     */
    public static function isDefaultFunction($expression)
    {
        $function = '(?:' . implode('|', static::DEFAULT_FUNCTIONS) . ')(?:\s*\(\s*\d*\s*\))?';
        $pattern = "/^\(?\s*$function(?:\s+ON\s+UPDATE\s+$function)?\s*\)?$/i";

        return (1 === preg_match($pattern, trim($expression))) || static::isLiteral($expression);
    }

    /**
     * A default given as a value: a number, NULL, TRUE, FALSE, a function accepted by isDefaultFunction(), or text
     * without quote characters, parentheses, semicolons, backslashes or comment markers.
     *
     * @param string $value
     *
     * @return bool
     */
    public static function isPlainDefault($value)
    {
        if (static::isDefaultFunction($value)) {
            return true;
        }

        return 1 !== preg_match('/[\'"`();\\\\]|--|\/\*/', $value);
    }

    /**
     * @param string $value
     *
     * @return bool
     */
    protected static function isLiteral($value)
    {
        return 1 === preg_match("/^\s*(?:[+-]?\d+(?:\.\d+)?|NULL|TRUE|FALSE|'(?:[^'\\\\]|'')*')\s*$/i", $value);
    }

    /**
     * @param string $text
     *
     * @return string the text with quoted parts left out
     */
    protected static function withoutQuotedText($text)
    {
        return preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.|\"\")*\"/s", "''", $text);
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    protected static function display($value)
    {
        if (!is_scalar($value)) {
            return gettype($value);
        }

        $text = preg_replace('/[\x00-\x1F\x7F]/', '?', (string)$value);

        return (mb_strlen($text) > 64) ? mb_substr($text, 0, 64) . '...' : $text;
    }
}
