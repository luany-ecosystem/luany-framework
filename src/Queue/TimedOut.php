<?php

namespace Luany\Framework\Queue;

/** An Error, so that a job's own catch (\Exception) does not swallow it. */
final class TimedOut extends \Error {}
