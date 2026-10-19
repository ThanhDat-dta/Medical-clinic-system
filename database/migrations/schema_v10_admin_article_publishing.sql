UPDATE articles
SET status = 'published',
    is_published = TRUE,
    published_at = COALESCE(published_at, NOW())
WHERE author_type = 'admin'
  AND status = 'pending';
