-- G30: budget sub-items. Additive only; budget_items rows are unchanged.
-- No foreign key (same as G24): the API deletes details together with their item inside one transaction.
CREATE TABLE budget_details (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 wedding_id INT NOT NULL,
 item_id INT NOT NULL,
 name VARCHAR(100) NOT NULL,
 unit_price INT NOT NULL DEFAULT 0,
 quantity INT NOT NULL DEFAULT 1,
 paid_amount INT NOT NULL DEFAULT 0,
 sort_order INT NOT NULL DEFAULT 0,
 KEY budget_details_item (wedding_id, item_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
