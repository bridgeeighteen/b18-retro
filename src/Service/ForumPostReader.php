<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Repository\ForumCacheRepository;

/**
 * Deep module for reading a forum post on the legacy portal.
 *
 * It owns fetching, Safe Mode rendering (content first, conservative contentHtml
 * fallback), view projection, and the single cache policy for one post.
 */
final class ForumPostReader
{
    public function __construct(
        private readonly Flarum $flarum,
        private readonly MarkdownPreparser $markdown,
        private readonly ForumCacheRepository $cache,
        private readonly PortalPage $portal,
        private readonly int $cacheTtlSeconds = 900,
    ) {
    }

    public function read(int $postId, ?int $now = null): ForumPostView
    {
        $cacheKey = 'wap-post:v2:' . $postId;
        if ($this->cacheTtlSeconds > 0) {
            $cached = $this->cache->get($cacheKey, $now);
            if ($cached !== null) {
                $view = ForumPostView::fromArray(json_decode($cached, true));
                if ($view !== null) {
                    return $view;
                }
            }
        }

        $post = $this->flarum->getPost($postId);
        $html = $this->renderFromPost($post->content, $post->contentHtml);
        $view = new ForumPostView(
            $post->id > 0 ? $post->id : $postId,
            $post->discussionTitle ?? ('帖子 #' . $postId),
            $post->author,
            $post->createdAt,
            $post->editedAt,
            $html,
            $post->discussionId,
            $post->number,
        );

        if ($this->cacheTtlSeconds > 0) {
            $encoded = json_encode($view->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $this->cache->put($cacheKey, $encoded, $this->cacheTtlSeconds, $now);
            }
        }

        return $view;
    }

    /**
     * Reads the clicked post (cached) plus the visible posts of its discussion.
     * Only the clicked post goes through the HTML cache; replies are rendered fresh
     * so new posts appear immediately after a reply.
     *
     * @return array{root: ForumPostView, posts: list<ForumPostView>}
     */
    public function readThread(int $postId): array
    {
        $root = $this->read($postId);
        if ($root->discussionId === null) {
            return ['root' => $root, 'posts' => [$root]];
        }

        $rawPosts = $this->flarum->getDiscussionPosts($root->discussionId, 50);
        $views = [];
        $rootIncluded = false;
        foreach ($rawPosts as $post) {
            if ($post->id === $root->id) {
                $views[] = $root;
                $rootIncluded = true;
                continue;
            }
            $html = $this->renderFromPost($post->content, $post->contentHtml);
            $views[] = new ForumPostView(
                $post->id,
                $root->title,
                $post->author,
                $post->createdAt,
                $post->editedAt,
                $html,
                $post->discussionId ?? $root->discussionId,
                $post->number,
            );
        }
        if (!$rootIncluded) {
            $views[] = $root;
        }

        return ['root' => $root, 'posts' => $views];
    }

    private function renderFromPost(string $markdown, string $fallbackHtml): string
    {
        if (trim($markdown) !== '') {
            return $this->markdown->toHtml($markdown);
        }

        // Conservative fallback for posts that only contain pre-rendered HTML.
        return $this->sanitizeFallbackHtml($fallbackHtml);
    }

    private function sanitizeFallbackHtml(string $html): string
    {
        // Flarum 1.x omits the raw `content` attribute unless the API actor can edit
        // the post, so legacy portals may only receive `contentHtml`. Keep the common
        // Markdown output tags (including headings, quotes and code blocks) while
        // stripping every attribute except a safe href on anchors.
        $allowedTags = 'p,br,strong,em,del,s,ul,ol,li,blockquote,code,pre,h1,h2,h3,h4,h5,h6,hr,a';
        $html = strip_tags($html, '<' . str_replace(',', '><', $allowedTags) . '>');

        $html = preg_replace_callback('#<a\b([^>]*)>#i', function (array $m): string {
            if (preg_match('#href\s*=\s*(["\'])(.*?)\1#is', $m[1], $href)) {
                $url = html_entity_decode($href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $safeUrl = $this->portal->safeUrl($url, true);
                if ($safeUrl !== null) {
                    return '<a href="' . $this->portal->escape($safeUrl) . '">';
                }
            }

            return '<a>';
        }, $html) ?? $html;

        $html = preg_replace('#<(p|br|strong|em|del|s|ul|ol|li|blockquote|code|pre|h[1-6]|hr)\b[^>]*>#i', '<$1>', $html) ?? $html;

        return preg_replace('#</?(?!p\b|br\b|strong\b|em\b|del\b|s\b|ul\b|ol\b|li\b|blockquote\b|code\b|pre\b|h[1-6]\b|hr\b|a\b)[a-z0-9-]+\b[^>]*>#i', '', $html) ?? $html;
    }
}
