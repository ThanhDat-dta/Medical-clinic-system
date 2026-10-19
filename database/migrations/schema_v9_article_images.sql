ALTER TABLE articles
    ADD COLUMN IF NOT EXISTS cover_image_url TEXT,
    ADD COLUMN IF NOT EXISTS content_images JSONB NOT NULL DEFAULT '[]'::jsonb;

UPDATE articles
SET cover_image_url = CASE category
        WHEN 'Tim mạch' THEN 'https://images.unsplash.com/photo-1530026405186-ed1f139313f8?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Thần kinh' THEN 'https://images.unsplash.com/photo-1559757148-5c350d0d3c56?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Sức khỏe trẻ em' THEN 'https://images.unsplash.com/photo-1519689680058-324335c77eba?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Da liễu' THEN 'https://images.unsplash.com/photo-1616394584738-fc6e612e71b9?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Lối sống lành mạnh' THEN 'https://images.unsplash.com/photo-1506126613408-eca07ce68773?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Dinh dưỡng' THEN 'https://images.unsplash.com/photo-1490645935967-10de6ba17061?auto=format&fit=crop&w=1400&q=85'
        WHEN 'Phòng ngừa bệnh' THEN 'https://images.unsplash.com/photo-1603398938378-e54eab446dde?auto=format&fit=crop&w=1400&q=85'
        ELSE 'https://images.unsplash.com/photo-1505751172876-fa1923c5c528?auto=format&fit=crop&w=1400&q=85'
    END
WHERE cover_image_url IS NULL OR cover_image_url = '';

UPDATE articles
SET content_images = CASE category
        WHEN 'Tim mạch' THEN '["https://images.unsplash.com/photo-1490645935967-10de6ba17061?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1505751172876-fa1923c5c528?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Thần kinh' THEN '["https://images.unsplash.com/photo-1506126613408-eca07ce68773?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1505751172876-fa1923c5c528?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Sức khỏe trẻ em' THEN '["https://images.unsplash.com/photo-1503919005314-30d93d07d823?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1505751172876-fa1923c5c528?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Da liễu' THEN '["https://images.unsplash.com/photo-1556229010-6c3f2c9ca5f8?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1505751172876-fa1923c5c528?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Lối sống lành mạnh' THEN '["https://images.unsplash.com/photo-1518611012118-696072aa579a?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1490645935967-10de6ba17061?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Dinh dưỡng' THEN '["https://images.unsplash.com/photo-1512621776951-a57141f2eefd?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1500648767791-00dcc994a43e?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        WHEN 'Phòng ngừa bệnh' THEN '["https://images.unsplash.com/photo-1576091160399-112ba8d25d1d?auto=format&fit=crop&w=1200&q=80","https://images.unsplash.com/photo-1603398938378-e54eab446dde?auto=format&fit=crop&w=1200&q=80"]'::jsonb
        ELSE '[]'::jsonb
    END
WHERE content_images = '[]'::jsonb;
