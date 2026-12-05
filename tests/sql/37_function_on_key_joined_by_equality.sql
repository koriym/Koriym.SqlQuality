-- Fine: the plan reads the key by equality despite the implicit cast
SELECT u.id, o.total_amount
FROM orders o
JOIN users u ON u.id = o.reference_code
WHERE o.status = :status;
