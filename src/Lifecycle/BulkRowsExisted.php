<?php

namespace Justrau\Orrery\Lifecycle;

use RuntimeException;

/**
 * Rolls back a tagged batch of JobStore::observeBulk(): its insert ignored a
 * row, and the affected count does not say which one. Never leaves the store.
 */
final class BulkRowsExisted extends RuntimeException {}
