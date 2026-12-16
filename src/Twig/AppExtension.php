<?php

namespace App\Twig;

use App\Entity\Task;
use App\Repository\PurchaseOrderRepository;
use App\Service\AvatarUploader;
use App\Service\ProductImageUploader;
use App\Service\SubscribeGuard;
use App\Service\UkPhoneFormatter;
use App\Service\UnsubscribeToken;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AppExtension extends AbstractExtension
{
    public function __construct(
        private readonly UrlGeneratorInterface $router,
        private readonly UnsubscribeToken $unsubscribeToken,
        private readonly UkPhoneFormatter $ukPhoneFormatter,
        private readonly AvatarUploader $avatarUploader,
        private readonly ProductImageUploader $productImageUploader,
        private readonly PurchaseOrderRepository $purchaseOrderRepository,
        private readonly SubscribeGuard $subscribeGuard,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('unsubscribe_url', $this->unsubscribeUrl(...)),
            new TwigFunction('avatar_url', $this->avatarUploader->getUrl(...)),
            new TwigFunction('product_image_url', $this->productImageUploader->getUrl(...)),
            new TwigFunction('subscribe_form_token', $this->subscribeGuard->issueToken(...)),
            new TwigFunction('purchase_orders_awaiting_approval', $this->purchaseOrderRepository->countAwaitingApproval(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('uk_phone', $this->ukPhoneFormatter->format(...)),
            new TwigFilter('tel_link', $this->ukPhoneFormatter->dialable(...)),
            new TwigFilter('email_blocks', $this->emailBlocks(...)),
            new TwigFilter('linkify', $this->linkify(...), ['is_safe' => ['html']]),
            new TwigFilter('linkify_html', $this->linkifyHtml(...), ['is_safe' => ['html']]),
            new TwigFilter('checklist', $this->checklist(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * Plain text with Markdown-style to-do lines: a line starting "[x]", "[ ]" or "[]" (optionally
     * after a list marker such as "- ") becomes a ticked or empty checkbox; runs of them form a
     * list. Everything else is escaped, linkified and kept line by line, with blank lines
     * separating paragraphs.
     * The boxes are for show unless $toggle is true: then each is a button carrying its position
     * (data-index, counting checklist lines only) and text (data-text) for a script to post, as on
     * the board's cards (AdminPlanController::taskChecklist).
     */
    public function checklist(?string $text, bool $toggle = false): string
    {
        $html = '';
        $index = 0;
        $items = [];
        $prose = [];
        $flushItems = static function () use (&$items, &$html): void {
            if ($items) {
                $html .= '<ul class="checklist">' . implode('', $items) . '</ul>';
                $items = [];
            }
        };
        $flushProse = static function () use (&$prose, &$html): void {
            if ($prose) {
                $html .= '<p>' . implode('<br>', $prose) . '</p>';
                $prose = [];
            }
        };

        foreach (preg_split('/\R/', trim((string) $text)) as $line) {
            if (trim($line) === '') {   // a blank line ends the paragraph or list
                $flushItems();
                $flushProse();
                continue;
            }
            if (preg_match(Task::CHECKLIST_LINE, $line, $m)) {
                $flushProse();
                $done = strtolower($m[1]) === 'x';
                $icon = $done ? 'bi-check-square-fill' : 'bi-square';
                $box = $toggle
                    ? sprintf('<button type="button" class="checklist__toggle" role="checkbox" aria-checked="%s" aria-label="%s"><i class="bi %s" aria-hidden="true"></i></button>',
                        $done ? 'true' : 'false', htmlspecialchars(trim($m[2]) ?: 'Step', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $icon)
                    : sprintf('<i class="bi %s" role="img" aria-label="%s"></i>', $icon, $done ? 'Done' : 'To do');
                $items[] = sprintf(
                    '<li class="checklist__item%s"%s>%s<span>%s</span></li>',
                    $done ? ' is-done' : '',
                    $toggle ? sprintf(' data-index="%d" data-text="%s"', $index, htmlspecialchars(trim($m[2]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) : '',
                    $box,
                    $this->linkify($m[2]),
                );
                $index++;
            } else {
                $flushItems();
                $prose[] = $this->linkify($line);
            }
        }
        $flushItems();
        $flushProse();

        return $html;
    }

    /**
     * Escapes plain text and turns any http(s):// or www. address in it into a link that opens in a
     * new tab. Trailing punctuation (a full stop ending the sentence, a closing bracket) is left
     * outside the link. Safe to chain with nl2br.
     */
    public function linkify(?string $text): string
    {
        return $this->linkifyEscaped(htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * The same for a block of HTML (e.g. a news post body from the editor): links bare addresses in
     * its text, leaving tags, attributes and anything already inside a link (or script/style) alone.
     */
    public function linkifyHtml(?string $html): string
    {
        $parts = preg_split('~(<!--.*?-->|<[^>]*>)~s', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $skipDepth = 0; // inside <a>, <script> or <style>

        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            if ($part[0] === '<') {
                if (preg_match('~^<(/?)(a|script|style)\b~i', $part, $m)) {
                    $skipDepth = max(0, $skipDepth + ($m[1] === '/' ? -1 : 1));
                }
                continue;
            }
            if ($skipDepth === 0) {
                $parts[$i] = $this->linkifyEscaped($part);
            }
        }

        return implode('', $parts);
    }

    /** Links the addresses in text that is already HTML-escaped. */
    private function linkifyEscaped(string $escaped): string
    {
        // An address runs to the next space, tag or quote, or a non-breaking space entity.
        return preg_replace_callback('~\b(?:https?://|www\.)(?:(?!&nbsp;|&#160;)[^\s<"])+~i', function (array $m): string {
            $url = $m[0];
            $trail = '';
            // Leave sentence punctuation and an unmatched closing bracket outside the link.
            while ($url !== '' && (preg_match('~[.,;:!?\'"]$~', $url) || str_ends_with($url, '&quot;') || str_ends_with($url, '&#039;')
                || (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')))) {
                $cut = preg_match('~&(?:quot|#039);$~', $url, $e) ? strlen($e[0]) : 1;
                $trail = substr($url, -$cut) . $trail;
                $url = substr($url, 0, -$cut);
            }
            $href = preg_match('~^https?://~i', $url) ? $url : 'https://' . $url;

            return '<a href="' . $href . '" target="_blank" rel="noopener nofollow">' . $url . '</a>' . $trail;
        }, $escaped);
    }

    /** Tags that, when a line starts with one, begin a block of HTML that must not be wrapped in <p>. */
    private const EMAIL_BLOCK_START = 'table|thead|tbody|tfoot|tr|td|th|ul|ol|li|div|blockquote|h[1-6]|hr|pre|p|center';

    /** Container tags whose open/close balance decides where a multi-line HTML block ends. */
    private const EMAIL_BLOCK_CONTAINER = 'table|ul|ol|div|blockquote|pre|center';

    /**
     * Splits a hand-written email body into renderable chunks: plain lines become paragraphs
     * ('p'), blank lines become spacers ('gap'), and HTML blocks (tables, lists…), even across
     * several lines, are kept whole ('html'). Wrapping each line of a table in its own <p>
     * produced invalid markup that browsers repair but Gmail mangles.
     *
     * $cellStyle is prepended to every <td>/<th> in HTML blocks, because Gmail doesn't reliably
     * apply <head> CSS; a cell's own style still wins as it comes later in the attribute.
     *
     * @return list<array{type: 'p'|'gap'|'html', html?: string}>
     */
    public function emailBlocks(string $body, string $cellStyle = ''): array
    {
        $blocks = [];
        $raw = null;
        $depth = 0;

        foreach (preg_split('/\R/', $body) as $line) {
            $trimmed = trim($line);

            if ($raw !== null || preg_match('/^<(?:' . self::EMAIL_BLOCK_START . ')\b/i', $trimmed)) {
                $raw = $raw === null ? $line : $raw . "\n" . $line;
                $depth += preg_match_all('/<(?:' . self::EMAIL_BLOCK_CONTAINER . ')\b/i', $line)
                    - preg_match_all('#</(?:' . self::EMAIL_BLOCK_CONTAINER . ')\s*>#i', $line);

                if ($depth <= 0) {
                    $blocks[] = ['type' => 'html', 'html' => $this->styleCells($raw, $cellStyle)];
                    $raw = null;
                    $depth = 0;
                }
                continue;
            }

            $blocks[] = $trimmed === '' ? ['type' => 'gap'] : ['type' => 'p', 'html' => $line];
        }

        if ($raw !== null) {
            $blocks[] = ['type' => 'html', 'html' => $this->styleCells($raw, $cellStyle)];
        }

        return $blocks;
    }

    private function styleCells(string $html, string $cellStyle): string
    {
        if ($cellStyle === '') {
            return $html;
        }
        $cellStyle = rtrim($cellStyle, '; ') . ';';

        return preg_replace_callback('/<(td|th)\b([^>]*)>/i', static function (array $m) use ($cellStyle): string {
            $attrs = $m[2];
            if (preg_match('/\bstyle\s*=\s*(["\'])/i', $attrs, $q, PREG_OFFSET_CAPTURE)) {
                $at = $q[1][1] + 1;
                $attrs = substr($attrs, 0, $at) . $cellStyle . substr($attrs, $at);
            } else {
                $attrs .= ' style="' . htmlspecialchars($cellStyle, ENT_QUOTES) . '"';
            }

            return '<' . $m[1] . $attrs . '>';
        }, $html);
    }

    public function unsubscribeUrl(string $email): string
    {
        return $this->router->generate('app_unsubscribe', [
            'email' => UnsubscribeToken::normaliseEmail($email),
            'token' => $this->unsubscribeToken->generate($email),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
