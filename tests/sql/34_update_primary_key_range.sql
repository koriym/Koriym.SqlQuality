-- Fine: UPDATE bounded by the primary key
UPDATE posts SET view_count = 0 WHERE id BETWEEN 1 AND 5;
