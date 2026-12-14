<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Http\Request;

/** Tells a browser navigation, such as a form submission, from an API or JavaScript client. */
final class BrowserRequest
{
    /**
     * Tell whether the request comes from a browser navigation: it names text/html and does not expect JSON.
     *
     * A client that accepts anything, such as curl or fetch() by default, is not one.
     *
     * @param Request $request The request.
     * @return bool True for a browser navigation.
     */
    public static function matches(Request $request): bool
    {
        return in_array('text/html', $request->getAcceptableContentTypes(), true) && ! $request->expectsJson();
    }
}
