<?php

/*
 * This file is part of SeAT
 *
 * Copyright (C) 2015 to present Leon Jacobs
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace Seat\Api\Http\Traits;

use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Trait Filterable.
 *
 * @package Seat\Api\Http\Traits
 */
trait Filterable
{
    /**
     * Apply OData filter over query.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function applyFilters(Request $request, Builder $query)
    {
        $filter = $request->query('$filter') ?? '';

        // postgresql cuts a value at a null byte
        if (! is_string($filter) || str_contains($filter, "\0"))
            abort(400, 'Invalid $filter.');

        if ($filter === '')
            return $query;

        $offset = 0;
        $this->readToken('', $filter, $offset);
        $this->applyExpression($query, $filter, $offset);

        // whatever can't be read must not be skipped, that would return more rows than asked for
        if ($offset < strlen($filter))
            abort(400, 'Invalid $filter.');

        return $query;
    }

    /**
     * Apply conditions and bracketed groups, up to the end of the filter or a closing bracket.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $filter
     * @param  int  $offset
     */
    private function applyExpression(Builder $query, string $filter, int &$offset)
    {
        // an unencoded + in the url is received as a space, so a date-time can have one before its offset
        $value = "'(?:[^']|'')*+'|\d{4}-\d{2}-\d{2}[Tt][\d:.]+ \d{2}(?::?\d{2})?\b|[\w.:+-]+";
        $condition = "(?'field'[a-z_]+)\s+(?'operator'eq|ne|gt|lt|ge|le)\s+(?'value'$value)";
        $join = 'and';

        do {
            if ($this->readToken('\(', $filter, $offset)) {
                $query->where(function ($group) use ($filter, &$offset) {
                    $this->applyExpression($group, $filter, $offset);
                }, null, null, $join);

                if (! $this->readToken('\)', $filter, $offset))
                    abort(400, 'Invalid $filter.');
            } elseif ($match = $this->readToken($condition, $filter, $offset)) {
                $this->addFilter($query, $match['field'], $match['operator'], $match['value'], $join);
            } else {
                abort(400, 'Invalid $filter.');
            }

            $match = $this->readToken("(?'join'(?i:and|or))\b", $filter, $offset);
            $join = strtolower($match['join'] ?? '');
        } while ($join !== '');
    }

    /**
     * Read a token and the spaces after it, and move the offset past them.
     *
     * @param  string  $pattern
     * @param  string  $filter
     * @param  int  $offset
     * @return array|null
     */
    private function readToken(string $pattern, string $filter, int &$offset): ?array
    {
        if (! preg_match("/\G$pattern\s*/u", $filter, $match, 0, $offset))
            return null;

        $offset += strlen($match[0]);

        return $match;
    }

    /**
     * Append filter to current query builder.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $field
     * @param  string  $operator
     * @param  $value
     * @param  string|null  $join
     */
    protected function addFilter(Builder $query, string $field, string $operator, $value, ?string $join = 'and')
    {
        // quoted values escape an apostrophe by doubling it
        if (str_starts_with($value, "'"))
            $value = str_replace("''", "'", substr($value, 1, -1));

        $value = $this->convertToUtc($value);

        if ($join == 'and')
            $query->where($field, $this->odataOperatorToQueryOperator($operator), $value);
        else
            $query->orWhere($field, $this->odataOperatorToQueryOperator($operator), $value);
    }

    /**
     * Dates are stored in UTC, and MariaDB ignores the offset of a date-time.
     *
     * @param  string  $value
     * @return string
     */
    private function convertToUtc(string $value): string
    {
        if (! preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?) ?(Z|[+ -]\d{2}(?::?\d{2})?)$/Di', $value, $match))
            return $value;

        $date = date_create($match[1] . 'T' . $match[2] . str_replace(' ', '+', $match[3]));

        // impossible dates such as 30 february only raise a warning
        if ($date === false || ! empty(date_get_last_errors()['warning_count']) || abs($date->getOffset()) >= 86400)
            abort(400, 'Invalid $filter.');

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Convert odata operator into an SQL query operator.
     *
     * @param  string  $operator
     * @return string
     */
    private function odataOperatorToQueryOperator(string $operator): string
    {
        switch ($operator) {
            case 'ne': return '<>';
            case 'gt': return '>';
            case 'lt': return '<';
            case 'ge': return '>=';
            case 'le': return '<=';
            default: return '=';
        }
    }
}
