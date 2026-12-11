<?php

class sql
{
    private static $link = null;

    public function __construct()
    {
        self::ensureLink();
    }

    private static function ensureLink(): void
    {
        $connString = synthTestConnectionString();
        if (self::$link) {
            try {
                if (pg_connection_status(self::$link) === PGSQL_CONNECTION_OK) {
                    return;
                }
            } catch (Throwable) {
                // pg_connect may return a process-shared handle that another test adapter closed.
            }
            self::$link = null;
        }

        self::$link = pg_connect($connString, PGSQL_CONNECT_FORCE_NEW);
        if (!self::$link) {
            die("Error in connection: " . pg_last_error());
        }
        pg_query(self::$link, "SET search_path TO synth, synth_meta, public");
    }

    /** Capture once before a catalogue transaction; its direct adapter never reconnects. */
    public function getCatalogueSqlConnection(): \PgSql\Connection
    {
        self::ensureLink();
        return self::$link;
    }

    public function isTransactionIdle(): bool
    {
        self::ensureLink();
        return pg_transaction_status(self::$link) === PGSQL_TRANSACTION_IDLE;
    }

    public function __destruct()
    {
        // Match production: wrapper destruction must not close the process-shared connection.
        // Tests that own the connection use close() explicitly during teardown.
    }

    public function close()
    {
        self::resetConnection();
    }

    // Release the process-shared test handle before a fixture database is replaced.
    public static function resetConnection(): void
    {
        if (self::$link) {
            try {
                @pg_close(self::$link);
            } catch (Throwable) {
                // The server may already have terminated the disposable connection.
            }
            self::$link = null;
        }
    }

    public function insert($table, $data)
    {
        self::ensureLink();
        $i=0;
        $values = [];
        if (empty($data)) {
            return false;
        }
        $columns = implode(', ', array_keys($data));
        foreach (array_keys($data) as $d) {
            $values[]='$'.(++$i);
        }
        $values = implode(', ', $values);

        $query = "INSERT INTO $table ($columns) VALUES ($values)";
        //error_log($query);
        $params = array_values($data);
        //error_log(print_r($params,true));
        $result = @pg_query_params(self::$link, $query, $params);
        if (!$result) {
            Logger::error(pg_last_error(self::$link));
            return false;
        }
        return true;
    }

    public function query($query)
    {
        self::ensureLink();
        return pg_query(self::$link, $query);
    }

    public function delete($table, $where = "FALSE")
    {
        self::ensureLink();
        $query = "DELETE FROM $table WHERE $where";
        pg_query(self::$link, $query);
    }

    public function update($table, $set, $where = "FALSE")
    {
        self::ensureLink();
        $query = "UPDATE $table SET $set WHERE $where";
        pg_query(self::$link, $query);
    }

    public function execQuery($sqlquery, array $params = [])
    {
        self::ensureLink();
        $result = $params === [] ? pg_query(self::$link, $sqlquery) : pg_query_params(self::$link, $sqlquery, $params);
        if (!$result) {
            Logger::error(pg_last_error(self::$link) . print_r(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12), true));
        }
        return $result;
    }

    public function fetchAll($q)
    {
        self::ensureLink();
        $result = pg_query(self::$link, $q);
        if (!$result) {
            Logger::error(pg_last_error(self::$link));
            return [];
        }

        $finalData = array();
        while ($row = pg_fetch_assoc($result)) {
            $finalData[] = $row;
        }


        return $finalData;
    }

    public function fetchOne($q)
    {
        self::ensureLink();
        $result = pg_query(self::$link, $q);
        if (!$result) {
            Logger::error(pg_last_error(self::$link));
            return [];
        }

        $finalData = array();
        while ($row = pg_fetch_assoc($result)) {
            $finalData = $row;
            break;
        }


        return $finalData;
    }

    public function fetchArray($res)
    {
        return pg_fetch_array($res);
    }

    public function escape($string)
    {
        self::ensureLink();
        if ($string)
            return pg_escape_string(self::$link,$string);
        else
            return "";
    }

    public function escapeLiteral($string)
    {
        self::ensureLink();
        return pg_escape_literal(self::$link, (string)$string);
    }

    public function GetLastError()
    {
        return self::$link ? pg_last_error(self::$link) . ' ' : 'SQL: connection not initialized. ';
    }

    public function updateRow($table, $data, $where)
    {
        self::ensureLink();
        $setClauses = [];
        $params = [];
        $i = 0;

        if (empty($data)) {
            return false;
        }

        foreach ($data as $column => $value) {
            $setClauses[] = "$column = $" . (++$i);
            $params[] = $value;
        }

        $set = implode(', ', $setClauses);

        $query = "UPDATE $table SET $set WHERE $where";

        $result = @pg_query_params(self::$link, $query, $params);
        if (!$result) {
            Logger::error(pg_last_error(self::$link));
            return false;
        }
        return true;
    }

    public function upsertRow($table, $data, $where) {
        self::ensureLink();
        // Check if the row exists
        $checkQuery = "SELECT 1 FROM $table WHERE $where LIMIT 1";
        $checkResult = pg_query(self::$link, $checkQuery);

        if (!$checkResult) {
            Logger::error(pg_last_error(self::$link) . print_r(debug_backtrace(), true));
            return false;
        }

        if (pg_num_rows($checkResult) > 0) {
            // Row exists, perform an update
            $setClauses = [];
            $params = [];
            $i = 0;

            foreach ($data as $column => $value) {
                $setClauses[] = "$column = $" . (++$i);
                $params[] = $value;
            }

            $set = implode(', ', $setClauses);
            $query = "UPDATE $table SET $set WHERE $where";
        } else {
            // Row does not exist, perform an insert
            $columns = array_keys($data);
            $placeholders = [];
            $params = [];
            $i = 0;

            foreach ($data as $value) {
                $placeholders[] = '$' . (++$i);
                $params[] = $value;
            }

            $columnList = implode(', ', $columns);
            $placeholderList = implode(', ', $placeholders);

            $query = "INSERT INTO $table ($columnList) VALUES ($placeholderList)";
        }

        // Execute the query
        $result = @pg_query_params(self::$link, $query, $params);
        if (!$result) {
            Logger::error(pg_last_error(self::$link) . print_r(debug_backtrace(), true));
            return false;
        }

        return true;
    }

    public function upsertRowTrx($table, $data, $whereCondition) {
        // Start a transaction
        pg_query(self::$link, "BEGIN");

        try {
            // Extract WHERE condition keys and values
            $whereClauses = [];
            $whereParams = [];
            $i = 0;

            foreach ($whereCondition as $column => $value) {
                $whereClauses[] = "$column = $" . (++$i); // Explicitly cast as TEXT
                $whereParams[] = (string) $value; // Convert value to string
            }


            $whereSql = implode(" AND ", $whereClauses);

            // Check if the row exists and lock it
            $checkQuery = "SELECT 1 FROM $table WHERE $whereSql FOR UPDATE";
            $checkResult = pg_query_params(self::$link, $checkQuery, $whereParams);

            if (!$checkResult) {
                throw new Exception(pg_last_error(self::$link));
            }

            if (pg_num_rows($checkResult) > 0) {
                // Row exists, perform an UPDATE (excluding WHERE fields)
                $setClauses = [];
                $params = [];
                foreach ($data as $column => $value) {
                    if (!array_key_exists($column, $whereCondition)) { // Exclude WHERE fields
                        $setClauses[] = "$column = $" . (++$i); // Explicitly cast as TEXT
                        $params[] = (string) $value; // Convert value to string
                    }
                }

                if (empty($setClauses)) {
                    throw new Exception("No updatable fields provided.");
                }

                $setSql = implode(', ', $setClauses);
                $query = "UPDATE $table SET $setSql WHERE $whereSql";

                // Merge params: first the update values, then the WHERE values
                $params = array_merge($params, $whereParams);
            } else {
                // Row does not exist, perform an INSERT
                $i = 0;
                $columns = array_keys($data);
                $placeholders = [];
                $params = [];

                foreach ($data as $index => $value) {
                    $placeholders[] = '$' . (++$i) ; // Explicitly cast as TEXT
                    $params[] = (string) $value; // Convert value to string
                }

                $columnList = implode(', ', $columns);
                $placeholderList = implode(', ', $placeholders);
                $query = "INSERT INTO $table ($columnList) VALUES ($placeholderList)";
            }

            // error_log($query . " " . print_r($params, true));

            // Execute the query
            $result = pg_query_params(self::$link, $query, $params);
            if (!$result) {
                throw new Exception(pg_last_error(self::$link));
            }

            // Commit transaction
            pg_query(self::$link, "COMMIT");

            return true;
        } catch (Exception $e) {
            // Rollback on error
            pg_query(self::$link, "ROLLBACK");
            Logger::error($e->getMessage() . print_r(debug_backtrace(), true));
            return false;
        }
    }

    // an upsert that completes in one query. Good for simple cases when a constraint can be used
    public function upsertRowOnConflict($tableName, $data, $conflictTarget) {
        // Prepare the column names for the INSERT statement.
        $columns = implode(', ', array_keys($data));

        // Take care of escaping here instead of requiring it before every upsert call
        $values = array_map(function($value) {
            return pg_escape_literal(self::$link, $value);
        }, array_values($data));
        $valuesString = implode(', ', $values);

        // EXCLUDED refers to the row that was attempted to be inserted.
        // This loop constructs "column = EXCLUDED.column" for each column in the data.
        $updateStatements = [];
        foreach ($data as $column => $value) {
            $updateStatements[] = "$column = EXCLUDED.$column";
        }
        $updateString = implode(', ', $updateStatements);

        // ON CONFLICT ... DO UPDATE is effectively an upsert
        // If the constraint in $conflictTarget is violated during the insert, an update will be done instead
        $sqlquery = "INSERT INTO $tableName ($columns) VALUES ($valuesString) " .
                    "ON CONFLICT ($conflictTarget) DO UPDATE SET $updateString;";

        $result = pg_query(self::$link, $sqlquery);

        if (!$result) {
            Logger::error(pg_last_error(self::$link) . print_r(debug_backtrace(), true));
            return false; // Indicate failure
        }

        return true; // Indicate success
    }

}

?>
