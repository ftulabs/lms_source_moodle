<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace qformat_llmimport;

defined('MOODLE_INTERNAL') || die();

/**
 * Raised when the llmimport service cannot be reached or answers with an error.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_exception extends \RuntimeException {

    /** @var int HTTP status code, or 0 when no HTTP response was received. */
    public $httpcode;

    /** @var string Human readable detail from the service or from curl. */
    public $detail;

    /**
     * Constructor.
     *
     * @param int $httpcode HTTP status code, 0 for transport errors.
     * @param string $detail Detail text.
     */
    public function __construct(int $httpcode, string $detail) {
        $this->httpcode = $httpcode;
        $this->detail = $detail;
        parent::__construct("llmimport service error (HTTP {$httpcode}): {$detail}");
    }
}
