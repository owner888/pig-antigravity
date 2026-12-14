<?php

declare(strict_types=1);

// Retain a migration notice for callers of the retired direct-HTTP script.
fwrite(STDERR, "The direct Antigravity model catalogue has been retired. Run `agy models` or `/antigravity.refresh` in pig.\n");
exit(1);
