<?php

declare(strict_types = 1);

namespace Modules\Core\Domain;

/**
 * AgentSearchTool: the WebMCP vocabulary a theme puts on its public search
 * form.
 *
 * A tool name is unique within a document, and every shipped theme renders one
 * search form for the same capability, so one name and one copy serve them all.
 * Discovery is kernel surface, which is why the owner lives here rather than in
 * the first theme that needed it: six themes reading one constant is not six
 * owners of a name.
 */
final class AgentSearchTool
{
    public const string NAME = 'searchArticles';

    public const string DESCRIPTION = 'Search published articles on this site by keyword.';

    public const string QUERY_DESCRIPTION = 'Words to look for in article titles and text.';
}
