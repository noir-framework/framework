<?php

declare(strict_types=1);

namespace Noirapi\Lib\View;

use Latte\CompileException;
use Latte\Compiler\Node;
use Latte\Compiler\Nodes\AuxiliaryNode;
use Latte\Compiler\PrintContext;
use Latte\Compiler\Tag;
use Latte\Engine;
use Latte\Extension;
use Noirapi\Config;
use Noirapi\Lib\Routing\Url;
use Override;

/**
 * @psalm-api
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is a
 * distinct Latte tag handler registered in getTags() - Latte's Extension
 * contract requires them to be callable, so this can't shrink below the tag count.
 */
class Macros extends Extension
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getTags(): array
    {
        return [
            'pager'      => [$this, 'pager'],
            'breadcrumb' => [$this, 'breadCrumb'],
            'topCss'     => [$this, 'topCss'],
            'bottomCss'  => [$this, 'bottomCss'],
            'topJs'      => [$this, 'topJs'],
            'bottomJs'   => [$this, 'bottomJs'],
            'active'     => [$this, 'active'],
            'title'      => [$this, 'title'],
            'message'    => [$this, 'message'],
            'nonce'      => [$this, 'nonce'],
            'head'       => [$this, 'head'],
            'csrf'       => [$this, 'csrf'],
            'csrfToken'  => [$this, 'csrfToken'],
            'link'       => [$this, 'link'],
        ];
    }

    /**
     * Part of a compiled template's name. Raise it when a tag's generated code changes: with autoRefresh off, the
     * templates compiled by an older version would stay in use.
     *
     * @psalm-pure
     */
    #[Override]
    public function getCacheKey(Engine $engine): mixed
    {
        return 2;
    }

    /**
     * url('user.show', id: 5) and absoluteUrl(...): see Noirapi\Lib\Routing\Url.
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            'url'         => static fn (string $name, mixed ...$params): string => Url::to($name, $params),
            'absoluteUrl' => static fn (string $name, mixed ...$params): string => Url::absolute($name, $params),
        ];
    }

    /**
     * The PHP expression for app/layouts/<file> when the app has one, else the framework's Templates/<file>: the
     * path is built when the template runs, not written into the compiled code, so a template compiled elsewhere
     * (`noirapi prebuild` on the build machine) finds it on any install path.
     */
    private static function bundledTemplate(string $file): string
    {
        return is_readable(Config::getLayouts() . '/' . $file)
            ? '\\Noirapi\\Config::getLayouts() . ' . var_export('/' . $file, true)
            : '\\Noirapi\\Config::getFrameworkDir() . ' . var_export('/Templates/' . $file, true);
    }

    /**
     * The page title, escaped. HTML entities already in it (`&ndash;`) are kept as they are.
     *
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnused
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function title(Tag $tag): Node
    {

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
            if(!empty($layout->title)) {
                echo htmlspecialchars((string) $layout->title, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8", false);
            }')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnused
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function pager(Tag $tag): Node
    {

        $file = self::bundledTemplate('pager.latte');

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                '
                if(empty($pager)) {
                    throw new RuntimeException("Pager is not setup");
                }

                if($pager->getPageCount() == 1) { $index_left = 0; $index_right = 0; }
                else if($pager->getPageCount() < 5) {
                    $index_left = (int)round($pager->getPageCount() / $pager->getPage(), 0, PHP_ROUND_HALF_UP)
                     + $pager->getPage();
                    $index_right = $pager->getPageCount()-$pager->getPage();
                }
                else if($pager->getPage() == 1) { $index_left = 0; $index_right = 4; }
                else if($pager->getPage() == 2) { $index_left = 1; $index_right = 3; }
                else if($pager->getPage() == $pager->getLastPage()) { $index_left = 4; $index_right = 0; }
                else if($pager->getPage() == $pager->getLastPage() -1 ) { $index_left = 3; $index_right = 1; }
                else { $index_left = 2; $index_right = 2; }

                $this->createTemplate(%raw, [
                    \'pager\' => $pager,
                    \'index_left\' => $index_left,
                    \'index_right\' => $index_right,
                 ], \'include\')->renderToContentType(\'html\');',
                $file
            )
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function breadcrumb(Tag $tag): Node
    {

        $file = self::bundledTemplate('BreadCrumbs.latte');

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                '$this->createTemplate(%raw, [ "breadcrumbs" => $this->params["layout"]->breadcrumbs ], "include")
                ->renderToContentType("html");',
                $file
            )
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @noinspection HtmlUnknownTarget
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function topCss(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                foreach($layout->get(\'top-css\') as $css) {
                    echo "<link rel=\"stylesheet\" href=\"" . \htmlspecialchars($css, ENT_QUOTES, \'UTF-8\', false) . "\"" . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . ">" . PHP_EOL;
                }
            ')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @noinspection HtmlUnknownTarget
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function bottomCss(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                foreach($layout->get(\'bottom-css\') as $css) {
                    echo "<link rel=\"stylesheet\" href=\"" . \htmlspecialchars($css, ENT_QUOTES, \'UTF-8\', false) . "\"" . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . ">" . PHP_EOL;
                }
            ')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @noinspection HtmlUnknownTarget
     * @noinspection JSUnresolvedVariable
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function topJs(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                foreach($layout->get(\'top-js\') as $js) {
                    if(\str_starts_with($js, \'/\') || \str_starts_with($js, \'http\')) {
                        echo "<script src=\"" . \htmlspecialchars($js, ENT_QUOTES, \'UTF-8\', false) . "\" " . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . "></script>" . PHP_EOL;
                    } else {
                        echo "<script " . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . ">$js</script>" . PHP_EOL;
                    }
               }
            ')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @noinspection HtmlUnknownTarget
     * @noinspection JSUnresolvedVariable
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function bottomJs(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                foreach($layout->get(\'bottom-js\') as $js) {
                    if(\str_starts_with($js, \'/\') || \str_starts_with($js, \'http\')) {
                        echo "<script src=\"" . \htmlspecialchars($js, ENT_QUOTES, \'UTF-8\', false) . "\" " . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . "></script>" . PHP_EOL;
                    } else {
                        echo "<script " . (!empty($nonce) ? " nonce=\"$nonce\"" : "") . ">$js</script>" . PHP_EOL;
                    }
                }
            ')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @throws CompileException
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function active(Tag $tag): Node
    {

        $tag->expectArguments();
        $res = $tag->parser->parseArguments();

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                '
                $active = %node;

                if(count($active) === 1) {
                    if(strtolower($request->controller) === $active[0]) {
                        echo \'active\';
                    }
                } else {
                    if(strtolower($request->controller) === $active[0] && strtolower($request->function) === $active[1]) { //phpcs:ignore
                        echo \'active\';
                    }
                }',
                $res
            )
        );
    }

    /**
     * @param Tag $tag
     * @return AuxiliaryNode
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function message(Tag $tag): AuxiliaryNode
    {

        $file = self::bundledTemplate('message.latte');

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                '
                $this->createTemplate(%raw, [
                    \'message\' => $message ?? null,
                    \'nonce\' => $nonce ?? null,
                 ], \'include\')->renderToContentType(\'html\');',
                $file
            )
        );
    }

    /**
     * @param Tag $tag
     * @return AuxiliaryNode
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function nonce(Tag $tag): AuxiliaryNode
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                if (!empty($nonce)) {
                    echo \'nonce="\' . \htmlspecialchars((string) $nonce, ENT_QUOTES) . \'"\';
                }
            ')
        );
    }

    /**
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @noinspection HtmlUnknownTarget
     * @noinspection JSUnresolvedVariable
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function head(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format('
                foreach($layout->head as $line) {
                    echo $line;
                }
            ')
        );
    }

    /**
     * {csrf}: the hidden CSRF field for a form (see Noirapi\Lib\Security\Csrf).
     *
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function csrf(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                'echo \'<input type="hidden" name="\' . \Noirapi\Lib\Security\Csrf::FIELD . \'" value="\' . '
                . '\htmlspecialchars(\Noirapi\Lib\Security\Csrf::token(), ENT_QUOTES) . \'">\';'
            )
        );
    }

    /**
     * {csrfToken}: the bare token, HTML-escaped, e.g. for <meta name="csrf-token" content="{csrfToken}">.
     *
     * @param Tag $tag
     * @return Node
     * @noinspection PhpUnusedParameterInspection
     * @psalm-suppress PossiblyUnusedParam
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") $tag is required by Latte's Tag-callback signature
     */
    public function csrfToken(Tag $tag): Node
    {
        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                'echo \htmlspecialchars(\Noirapi\Lib\Security\Csrf::token(), ENT_QUOTES);'
            )
        );
    }

    /**
     * {link user.show, id: 5}: the URL of a named route (Noirapi\Lib\Routing\Url::to()),
     * escaped for where it is printed.
     *
     * @param Tag $tag
     * @return Node
     * @throws CompileException
     */
    public function link(Tag $tag): Node
    {
        $tag->expectArguments();
        $name = $tag->parser->parseUnquotedStringOrExpression();
        $tag->parser->stream->tryConsume(',');
        $args = $tag->parser->parseArguments();

        return new AuxiliaryNode(
            fn (PrintContext $context) => $context->format(
                'echo %escape(\Noirapi\Lib\Routing\Url::to(%node, %node)) %line;',
                $name,
                $args,
                $tag->position,
            ),
            [$name, $args],
        );
    }
}
