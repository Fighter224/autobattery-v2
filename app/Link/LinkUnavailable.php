<?php

namespace App\Link;

use RuntimeException;

/** Another system could not be reached, or refused the request. */
class LinkUnavailable extends RuntimeException {}
