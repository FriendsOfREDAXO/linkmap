<?php

namespace FriendsOfRedaxo\Linkmap\Source;

use FriendsOfRedaxo\Linkmap\Link\LinkResolver;
use FriendsOfRedaxo\Linkmap\TableConfig;
use IntlDateFormatter;
use rex;
use rex_addon;
use rex_csrf_token;
use rex_formatter;
use rex_i18n;
use rex_sql;
use rex_sql_table;
use rex_url;
use rex_yform_manager_dataset;
use rex_yform_manager_field;
use rex_yform_manager_query;
use rex_yform_manager_table;
use rex_yform_manager_table_perm_edit;
use rex_yform_manager_table_perm_view;
use Throwable;

use function count;
use function in_array;
use function is_string;
use function method_exists;

/**
 * YForm-Tabellen als Datensatz-Quelle. Welche Tabellen und wie (Label,
 * Suchspalten, Sortierung, Filter, Sprachspalte) steht in TableConfig
 * (Einstellungsseite). Rechte: yform_manager_table_view bzw. _edit.
 */
final class YFormSourceProvider implements SourceProviderInterface
{
    public const ID = 'yform';
    private const PER_PAGE = 50;

    public static function isAvailable(): bool
    {
        return rex_addon::get('yform')->isAvailable() && class_exists(rex_yform_manager_table::class);
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getLabel(): string
    {
        return rex_i18n::msg('linkmap_source_yform');
    }

    public function getIcon(): string
    {
        return 'fa-solid fa-database';
    }

    public function ownsLink(string $link): bool
    {
        return LinkResolver::isLink($link);
    }

    public function hasContainerAccess(string $container): bool
    {
        return null !== rex_yform_manager_table::get($container) && $this->hasTablePerm($container);
    }

    public function getContainers(): array
    {
        $containers = [];
        foreach (TableConfig::enabledTables() as $tableName) {
            $table = rex_yform_manager_table::get($tableName);
            if (null === $table || !$this->hasTablePerm($tableName)) {
                continue;
            }
            $containers[] = [
                'id' => $tableName,
                'label' => rex_i18n::translate($table->getName()),
                'icon' => 'fa-solid fa-table-list',
                'linkable' => LinkResolver::tableIsLinkable($tableName),
                'clangAware' => $this->isClangAware($tableName),
                'addUrl' => $this->addUrl($table),
            ];
        }
        return $containers;
    }

    public function browse(string $container, string $query, int $page, int $clang, string $sort = '', string $dir = 'asc'): array
    {
        // Freigabe (TableConfig) steuert nur die Sichtbarkeit in der Sidebar
        // (getContainers()); Relation-Felder adressieren Tabellen direkt.
        $table = rex_yform_manager_table::get($container);
        if (null === $table || !$this->hasTablePerm($container)) {
            return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'columns' => [], 'sort' => '', 'dir' => 'asc'];
        }
        $config = TableConfig::get($container) ?? [];
        $columns = $this->columns($container);
        $listColumns = $this->listColumns($table, $config, $columns);
        $dir = 'desc' === strtolower($dir) ? 'DESC' : 'ASC';
        $sortColumn = $this->sortColumn($sort, $listColumns, $config, $columns);

        $q = rex_yform_manager_query::get($container);
        $alias = $q->getTableAlias();

        $filter = trim((string) ($config['filter'] ?? ''));
        if ('' !== $filter && $this->isSafeSql($filter)) {
            $q->whereRaw($filter);
        }

        $clangField = trim((string) ($config['clang_field'] ?? ''));
        if ('' !== $clangField && in_array($clangField, $columns, true)) {
            $q->where($clangField, $clang);
        }

        $query = trim($query);
        if ('' !== $query) {
            $searchColumns = $this->searchColumns($table, $config, $columns);
            $conditions = [];
            $params = [];
            foreach ($searchColumns as $i => $column) {
                $conditions[] = $alias . '.' . rex_sql::factory()->escapeIdentifier($column) . ' LIKE :lm_q' . $i;
                $params['lm_q' . $i] = '%' . rex_sql::factory()->escapeLikeWildcards($query) . '%';
            }
            if (ctype_digit($query)) {
                $conditions[] = $alias . '.id = :lm_id';
                $params['lm_id'] = (int) $query;
            }
            if ([] !== $conditions) {
                $q->whereRaw(implode(' OR ', $conditions), $params);
            }
        }

        $total = (clone $q)->count();
        $pages = (int) ceil($total / self::PER_PAGE);
        $page = max(1, min($page, max(1, $pages)));

        $order = trim((string) ($config['order'] ?? ''));
        if (null !== $sortColumn) {
            $q->orderBy($sortColumn, $dir);
        } elseif ('' !== $order && preg_match('~^[a-z0-9_]+(\s+(asc|desc))?(\s*,\s*[a-z0-9_]+(\s+(asc|desc))?)*$~i', $order)) {
            foreach (explode(',', $order) as $part) {
                $bits = explode(' ', preg_replace('~\s+~', ' ', trim($part)) ?? '');
                $q->orderBy($bits[0], 'DESC' === strtoupper($bits[1] ?? 'ASC') ? 'DESC' : 'ASC');
            }
        } else {
            $q->orderBy('id', 'DESC');
        }

        $q->limit(($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $linkable = LinkResolver::tableIsLinkable($container);
        $items = [];
        foreach ($q->find() as $dataset) {
            if ($dataset instanceof rex_yform_manager_dataset) {
                $item = $this->item($dataset, $table, $config, $columns);
                $item['cells'] = $this->cells($dataset, $table, $listColumns);
                // Moegliche URLs je Datensatz (Schema-Label + URL) fuer die
                // Link-Spalte: Badge zeigt die Art, Tooltip die URLs.
                $item['urls'] = $linkable ? LinkResolver::candidates($container, $dataset->getId(), $clang) : [];
                $items[] = $item;
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'columns' => $listColumns,
            'clangAware' => $this->isClangAware($container),
            'sort' => null !== $sortColumn ? $sort : '',
            'dir' => strtolower($dir),
            'addUrl' => $this->addUrl($table),
            'containerLabel' => rex_i18n::translate($table->getName()),
        ];
    }

    /**
     * URL zum Anlegen eines Datensatzes im YForm Table Manager (neues
     * Fenster). rex_yform_manager::url() haengt das CSRF-Token nur bei
     * func=edit an, YForm verlangt es aber auch fuer func=add -- deshalb
     * selbst gebaut; unescaped (kein &amp;), landet in JSON.
     */
    private function addUrl(rex_yform_manager_table $table): string
    {
        if (!$this->canEdit($table)) {
            return '';
        }
        $params = ['table_name' => $table->getTableName(), 'func' => 'add', 'rex_yform_manager_popup' => 0]
            + rex_csrf_token::factory($table->getCSRFKey())->getUrlParams();
        return rex_url::backendPage('yform/manager/data_edit', $params, false);
    }

    /**
     * Spalten der Listenansicht: "label" (Bezeichnung aus dem Label-Template)
     * plus die in der Konfiguration genannten Spalten, sonst die im YForm
     * Table Manager sichtbaren Felder (max. 5, ohne Textareas/Medien).
     *
     * @param array<string, mixed> $config
     * @param list<string> $columns
     * @return list<array{key: string, label: string, sortable: bool}>
     */
    private function listColumns(rex_yform_manager_table $table, array $config, array $columns): array
    {
        $labelColumn = $this->labelColumn($config, $columns);
        $result = [['key' => 'label', 'label' => rex_i18n::msg('linkmap_col_label'), 'sortable' => null !== $labelColumn]];

        $configured = array_values(array_filter(array_map('trim', explode(',', (string) ($config['columns'] ?? ''))), static fn (string $c): bool => '' !== $c));
        $fieldLabels = [];
        foreach ($table->getValueFields() as $field) {
            $fieldLabels[$field->getName()] = ['label' => rex_i18n::translate($field->getLabel()), 'type' => $field->getTypeName(), 'hidden' => $field->isHiddenInList()];
        }

        $template = self::labelTemplate($config);
        $duplicateColumn = '' === $template || 1 === preg_match('~^\{([a-z0-9_]+)\}$~i', $template) ? $labelColumn : null;

        $keys = [];
        if ([] !== $configured) {
            $keys = $configured;
        } else {
            foreach ($fieldLabels as $name => $info) {
                if (!$info['hidden'] && !in_array($info['type'], ['textarea', 'be_media', 'be_medialist', 'html', 'php', 'upload'], true)) {
                    $keys[] = $name;
                }
            }
        }
        foreach ($keys as $key) {
            // Eine Spalte entfällt nur, wenn die Bezeichnung genau sie zeigt (Vorlage „{spalte}“ oder
            // automatische Bezeichnung) – sonst stünde derselbe Wert doppelt da. Bei „{name} {nachname}“
            // bleibt „name“ als Spalte erhalten.
            if ('id' === $key || !in_array($key, $columns, true) || $key === $duplicateColumn) {
                continue;
            }
            if (count($result) >= 6) {
                break;
            }
            $result[] = ['key' => $key, 'label' => $fieldLabels[$key]['label'] ?? $key, 'sortable' => true];
        }
        return $result;
    }

    /**
     * @param list<array{key: string, label: string, sortable: bool}> $listColumns
     * @param array<string, mixed> $config
     * @param list<string> $columns
     */
    private function sortColumn(string $sort, array $listColumns, array $config, array $columns): ?string
    {
        if ('' === $sort) {
            return null;
        }
        if ('id' === $sort) {
            return 'id';
        }
        if ('label' === $sort) {
            return $this->labelColumn($config, $columns);
        }
        foreach ($listColumns as $column) {
            if ($column['key'] === $sort && $column['sortable'] && in_array($sort, $columns, true)) {
                return $sort;
            }
        }
        return null;
    }

    /**
     * DB-Spalte hinter der Bezeichnung (fuer die Sortierung): erste Spalte
     * des Label-Templates, sonst die Fallback-Spalte (name/title/...).
     *
     * @param array<string, mixed> $config
     * @param list<string> $columns
     */
    private function labelColumn(array $config, array $columns): ?string
    {
        $template = self::labelTemplate($config);
        if ('' !== $template && preg_match('~\{([a-z0-9_]+)\}~i', $template, $m) && in_array($m[1], $columns, true)) {
            return $m[1];
        }
        foreach (['name', 'title', 'titel', 'label', 'headline', 'subject'] as $candidate) {
            if (in_array($candidate, $columns, true)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Zellen der Listenansicht: Werte werden wie in der YForm-Datenliste
     * aufgeloest (Relationen, Auswahlfelder, be_link ...), Datumsangaben in
     * der Kurzform der Backend-Sprache. Sortiert wird weiterhin die Rohspalte.
     *
     * @param list<array{key: string, label: string, sortable: bool}> $listColumns
     * @return array<string, string>
     */
    private function cells(rex_yform_manager_dataset $dataset, rex_yform_manager_table $table, array $listColumns): array
    {
        $cells = [];
        foreach ($listColumns as $column) {
            if ('label' === $column['key']) {
                continue;
            }
            $value = $this->displayValue($dataset, $table, $column['key']);
            $cells[$column['key']] = mb_strlen($value) > 60 ? mb_substr($value, 0, 57) . '…' : $value;
        }
        return $cells;
    }

    /** Anzeigewert einer Spalte (siehe cells()). */
    private function displayValue(rex_yform_manager_dataset $dataset, rex_yform_manager_table $table, string $key): string
    {
        $raw = $dataset->getValue($key);
        $raw = is_scalar($raw) ? trim((string) $raw) : '';
        $field = $this->valueField($table, $key);
        $type = null !== $field ? $field->getTypeName() : $this->sqlDateType($table->getTableName(), $key);

        if (in_array($type, ['date', 'datetime', 'datestamp', 'timestamp'], true)) {
            return self::formatDate($raw, 'date' === $type);
        }
        if ('' === $raw || null === $field) {
            return strip_tags($raw);
        }

        $class = 'rex_yform_value_' . $type;
        if (!class_exists($class) || !method_exists($class, 'getListValue')) {
            return strip_tags($raw);
        }
        // Vertrag wie rex_yform_manager: "list" liefert Werte des Datensatzes
        // (Relationstabellen, Filter der be_manager_relation).
        $listProxy = new class($dataset) {
            public function __construct(private readonly rex_yform_manager_dataset $dataset) {}

            public function getValue(string $key): mixed
            {
                return $this->dataset->getValue($key);
            }
        };
        try {
            /** @var callable(array<string, mixed>): mixed $callback */
            $callback = [$class, 'getListValue'];
            $html = (string) $callback([
                'value' => $raw,
                'subject' => $raw,
                'field' => $key,
                'list' => $listProxy,
                'params' => ['field' => $field->toArray(), 'fields' => $table->getFields()],
            ]);
        } catch (Throwable) {
            return strip_tags($raw);
        }
        $text = trim(strip_tags((string) preg_replace('~<br\s*/?>~i', ', ', $html)));
        return '' !== $text ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5) : strip_tags($raw);
    }

    /** Kurzform (IntlDateFormatter::SHORT) in der Sprache des Backend-Users, leere/Null-Daten bleiben leer. */
    private static function formatDate(string $raw, bool $dateOnly): string
    {
        if ('' === $raw || str_starts_with($raw, '0000-00-00') || '0' === $raw) {
            return '';
        }
        return $dateOnly
            ? rex_formatter::intlDate($raw, IntlDateFormatter::SHORT)
            : rex_formatter::intlDateTime($raw, [IntlDateFormatter::SHORT, IntlDateFormatter::SHORT]);
    }

    /** @var array<string, array<string, rex_yform_manager_field>> */
    private array $valueFieldCache = [];

    private function valueField(rex_yform_manager_table $table, string $key): ?rex_yform_manager_field
    {
        $tableName = $table->getTableName();
        if (!isset($this->valueFieldCache[$tableName])) {
            $this->valueFieldCache[$tableName] = [];
            foreach ($table->getValueFields() as $field) {
                $this->valueFieldCache[$tableName][$field->getName()] = $field;
            }
        }
        return $this->valueFieldCache[$tableName][$key] ?? null;
    }

    /** SQL-Typ fuer Spalten ohne YForm-Feld (createdate, updatedate ...): 'date', 'datetime', 'timestamp' oder ''. */
    private function sqlDateType(string $tableName, string $key): string
    {
        if ('' === $tableName) {
            return '';
        }
        $column = rex_sql_table::get($tableName)->getColumn($key);
        if (null === $column) {
            return '';
        }
        $type = strtolower($column->getType());
        return in_array($type, ['date', 'datetime', 'timestamp'], true) ? $type : '';
    }

    public function resolve(string $link, int $clang): ?array
    {
        $parsed = LinkResolver::parse($link);
        if (null === $parsed) {
            return null;
        }
        $table = rex_yform_manager_table::get($parsed['table']);
        if (null === $table || !$this->hasTablePerm($parsed['table'])) {
            return null;
        }
        $dataset = rex_yform_manager_dataset::get($parsed['id'], $parsed['table']);
        if (null === $dataset) {
            return null;
        }
        $item = $this->item($dataset, $table, TableConfig::get($parsed['table']) ?? [], $this->columns($parsed['table']));
        $item['link'] = $link;
        $item['scheme'] = $parsed['scheme'];
        return $item;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    private function item(rex_yform_manager_dataset $dataset, rex_yform_manager_table $table, array $config, array $columns): array
    {
        $tableName = $table->getTableName();
        $name = $this->label($dataset, $config, $columns);
        $status = in_array('status', $columns, true) ? (int) $dataset->getValue('status') : null;
        // Eine Relation "status" (Verweis auf eine Statustabelle) sagt nichts über online/offline
        $statusField = $table->getValueFields()['status'] ?? null;
        if (null !== $statusField && str_starts_with((string) $statusField->getTypeName(), 'be_manager_relation')) {
            $status = null;
        }
        $meta = [];
        foreach (['updatedate', 'createdate'] as $dateColumn) {
            if (in_array($dateColumn, $columns, true) && '' !== (string) $dataset->getValue($dateColumn)) {
                $meta[] = self::formatDate((string) $dataset->getValue($dateColumn), false);
                break;
            }
        }

        return [
            'id' => $dataset->getId(),
            'link' => LinkResolver::build($tableName, $dataset->getId()),
            'name' => $name,
            'label' => $name,
            'meta' => implode(' · ', $meta),
            'online' => null === $status || 1 === $status,
            'status' => $status,
            'source' => self::ID,
            'container' => $tableName,
            'containerLabel' => rex_i18n::translate($table->getName()),
            'linkable' => LinkResolver::tableIsLinkable($tableName),
            'editUrl' => $this->editUrl($table, $dataset->getId()),
        ];
    }

    /**
     * Sprachabhaengig ist eine Tabelle nur, wenn ein Sprachfeld konfiguriert
     * ist und existiert -- sonst ist die Sprachwahl im Picker sinnlos.
     */
    private function isClangAware(string $tableName): bool
    {
        $clangField = trim((string) ((TableConfig::get($tableName) ?? [])['clang_field'] ?? ''));
        return '' !== $clangField && in_array($clangField, $this->columns($tableName), true);
    }

    /** Bearbeiten-URL (YForm-Formular, neues Fenster) -- nur mit Bearbeitungsrecht. */
    private function editUrl(rex_yform_manager_table $table, int $id): string
    {
        if (!$this->canEdit($table)) {
            return '';
        }
        $params = ['table_name' => $table->getTableName(), 'data_id' => $id, 'func' => 'edit', 'rex_yform_manager_popup' => 0]
            + rex_csrf_token::factory($table->getCSRFKey())->getUrlParams();
        return rex_url::backendPage('yform/manager/data_edit', $params, false);
    }

    private function canEdit(rex_yform_manager_table $table): bool
    {
        $user = rex::getUser();
        if (null === $user) {
            return false;
        }
        $edit = $user->getComplexPerm('yform_manager_table_edit');
        return $user->isAdmin() || ($edit instanceof rex_yform_manager_table_perm_edit && $edit->hasPerm($table->getTableName()));
    }

    /**
     * Bezeichnungs-Vorlage aus der Konfiguration – nur mit mindestens einem Platzhalter {spalte}.
     * Reiner Text (z. B. „Künstler“) stünde sonst in jeder Zeile gleich; dann gilt die automatische
     * Bezeichnung (name/title/… bzw. erste Textspalte).
     *
     * @param array<string, mixed> $config
     */
    public static function labelTemplate(array $config): string
    {
        $template = trim((string) ($config['label'] ?? ''));

        return 1 === preg_match('~\{[a-z0-9_]+\}~i', $template) ? $template : '';
    }

    /**
     * Label aus Template "{spalte} ..." oder Fallback (name/title/erste Textspalte/id).
     *
     * @param array<string, mixed> $config
     * @param list<string> $columns
     */
    private function label(rex_yform_manager_dataset $dataset, array $config, array $columns): string
    {
        $template = self::labelTemplate($config);
        if ('' !== $template) {
            $table = $dataset->getTable();
            // Platzhalter liefern den Anzeigewert (Relation aufgeloest, Datum kurz)
            $label = preg_replace_callback('~\{([a-z0-9_]+)\}~i', function (array $m) use ($dataset, $table): string {
                return $dataset->hasValue($m[1]) ? $this->displayValue($dataset, $table, $m[1]) : '';
            }, $template);
            $label = trim((string) $label);
            if ('' !== $label) {
                return $label;
            }
        }
        foreach (['name', 'title', 'titel', 'label', 'headline', 'subject'] as $candidate) {
            if (in_array($candidate, $columns, true) && '' !== trim((string) $dataset->getValue($candidate))) {
                return trim((string) $dataset->getValue($candidate));
            }
        }
        foreach ($columns as $column) {
            if (in_array($column, ['id', 'status', 'prio', 'createdate', 'updatedate', 'createuser', 'updateuser'], true)) {
                continue;
            }
            $value = $dataset->getValue($column);
            if (is_string($value) && '' !== trim($value) && !is_numeric($value)) {
                return mb_substr(trim(strip_tags($value)), 0, 80);
            }
        }
        return '#' . $dataset->getId();
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $columns
     * @return list<string>
     */
    private function searchColumns(rex_yform_manager_table $table, array $config, array $columns): array
    {
        $configured = array_values(array_filter(array_map('trim', explode(',', (string) ($config['search'] ?? ''))), static fn (string $c): bool => '' !== $c));
        $configured = array_values(array_filter($configured, static fn (string $c): bool => in_array($c, $columns, true)));

        if ([] !== $configured) {
            return $configured;
        }

        $result = [];
        foreach ($table->getValueFields() as $field) {
            $name = $field->getName();
            if (!in_array($name, $columns, true)) {
                continue;
            }
            if ($field->isSearchable() || in_array($field->getTypeName(), ['text', 'textarea'], true)) {
                $result[] = $name;
            }
        }
        if ([] === $result) {
            foreach (['name', 'title', 'titel', 'label'] as $candidate) {
                if (in_array($candidate, $columns, true)) {
                    $result[] = $candidate;
                }
            }
        }
        return array_values(array_unique($result));
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        static $cache = [];
        if (!isset($cache[$table])) {
            $sql = rex_sql::factory();
            $sql->setQuery('SELECT * FROM ' . $sql->escapeIdentifier($table) . ' LIMIT 0');
            $cache[$table] = $sql->getFieldnames();
        }
        return $cache[$table];
    }

    private function hasTablePerm(string $table): bool
    {
        $user = rex::getUser();
        if (null === $user) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        $view = $user->getComplexPerm('yform_manager_table_view');
        $edit = $user->getComplexPerm('yform_manager_table_edit');
        return ($view instanceof rex_yform_manager_table_perm_view && $view->hasPerm($table))
            || ($edit instanceof rex_yform_manager_table_perm_edit && $edit->hasPerm($table));
    }

    /** Filter-Klauseln aus der Konfiguration: keine Statement-Trenner, keine Kommentare. */
    private function isSafeSql(string $sql): bool
    {
        return !preg_match('~;|--|/\*|\*/|\bunion\b|\binto\b|\bload_file\b~i', $sql) && count(explode(';', $sql)) === 1;
    }
}
