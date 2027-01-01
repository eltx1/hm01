<?php

namespace App\Services\Gam;

use RuntimeException;

/** Local reason codes only. Google's error bodies may contain private data. */
final class GamInteractiveReportException extends RuntimeException {}
