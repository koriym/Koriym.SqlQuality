-- Problem: UPDATE that walks the whole clustered index to find rows by an unindexed column
UPDATE posts SET view_count = 0 WHERE title = 'abc';
