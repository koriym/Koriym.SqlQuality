-- Problem: the sort reads every row before LIMIT applies
SELECT * FROM users ORDER BY name LIMIT 10;
