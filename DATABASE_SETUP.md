# Inventory Management System - Database Setup Guide

## 📋 Database Structure Overview

The inventory management system uses the following database tables:

### 1. **branches** Table
Stores all branch information for the organization.

| Field | Type | Description |
|-------|------|-------------|
| id | INT (Primary Key) | Unique branch identifier |
| code | VARCHAR(50) UNIQUE | Branch code (e.g., 'main', 'branch_a') |
| name | VARCHAR(100) | Branch name (e.g., 'Main Branch') |
| location | VARCHAR(255) | Physical location of the branch |
| phone | VARCHAR(20) | Contact phone number |
| email | VARCHAR(100) | Branch email address |
| created_at | TIMESTAMP | Record creation timestamp |
| updated_at | TIMESTAMP | Last update timestamp |

### 2. **products** Table
Master product catalog with product specifications.

| Field | Type | Description |
|-------|------|-------------|
| id | INT (Primary Key) | Unique product identifier |
| product_code | VARCHAR(50) UNIQUE | Product code (e.g., 'PRD-001') |
| name | VARCHAR(150) | Product name |
| category | VARCHAR(100) | Product category (e.g., 'LPG Cylinders') |
| type | VARCHAR(100) | Product type (e.g., 'Standard', 'Large') |
| description | TEXT | Detailed product description |
| price | DECIMAL(10,2) | Unit price of the product |
| min_stock | INT | Minimum stock level threshold |
| created_at | TIMESTAMP | Record creation timestamp |
| updated_at | TIMESTAMP | Last update timestamp |

### 3. **inventory_items** Table
Current stock levels of products per branch.

| Field | Type | Description |
|-------|------|-------------|
| id | INT (Primary Key) | Unique inventory record identifier |
| inventory_code | VARCHAR(50) UNIQUE | Inventory code (e.g., 'INV-001') |
| product_id | INT (Foreign Key) | Reference to products table |
| branch_id | INT (Foreign Key) | Reference to branches table |
| filled_qty | INT | Number of filled cylinders/units |
| empty_qty | INT | Number of empty cylinders/units |
| total_qty | INT (Generated Column) | Auto-calculated: filled_qty + empty_qty |
| status | ENUM | 'Normal', 'Low Stock', or 'Critical' |
| last_updated | TIMESTAMP | Last inventory update time |
| Unique Index | (product_id, branch_id) | Ensures one product per branch |

### 4. **stock_movements** Table
Audit trail of all inventory transactions.

| Field | Type | Description |
|-------|------|-------------|
| id | INT (Primary Key) | Unique movement record identifier |
| movement_code | VARCHAR(50) UNIQUE | Movement code (e.g., 'MOV-001') |
| action_type | ENUM | 'Stock In', 'Stock Out', 'Transfer', 'Adjustment', 'Repair' |
| product_id | INT (Foreign Key) | Reference to products table |
| source_branch_id | INT (Foreign Key) | Sending branch (for transfers/stock out) |
| destination_branch_id | INT (Foreign Key) | Receiving branch (for transfers/stock in) |
| quantity | INT | Quantity moved |
| remarks | TEXT | Additional notes about the transaction |
| user_id | INT | User who performed the action |
| user_name | VARCHAR(100) | Name of the user |
| created_at | TIMESTAMP | Transaction timestamp |

### 5. **low_stock_alerts** View
Auto-generated view for detecting low stock items. Automatically filters inventory items below their minimum stock level.

| Field | Type | Description |
|-------|------|-------------|
| inventory_code | VARCHAR(50) | Inventory code |
| item_name | VARCHAR(150) | Product name |
| branch_name | VARCHAR(100) | Branch name |
| current_stock | INT | Current stock level |
| minimum_stock | INT | Minimum required stock |
| severity | ENUM | 'Normal', 'Warning', 'Critical', 'Out of Stock' |

---

## 🔧 Installation Steps

### Step 1: Create the Database
```bash
mysql -u root -p
```

```sql
CREATE DATABASE tinandmig;
USE tinandmig;
```

### Step 2: Import the SQL Schema
```bash
mysql -u root -p tinandmig < database/inventory_schema.sql
```

Or manually run the `database/inventory_schema.sql` file in your MySQL client.

### Step 3: Update Database Configuration
Edit `config/connect.php` with your database credentials:

```php
<?php
$host = 'localhost';
$user = 'root';  // Your MySQL username
$password = '';  // Your MySQL password
$database = 'tinandmig';

$conn = new mysqli($host, $user, $password, $database);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Set charset to UTF-8
$conn->set_charset("utf8");
?>
```

---

## 📊 Database Relationships

```
branches (1)
    ↓ ↑
    ├─── inventory_items (Many)
    │    ├─ product_id → products(id)
    │    └─ branch_id → branches(id)
    │
    └─── stock_movements (Many)
         ├─ source_branch_id → branches(id)
         ├─ destination_branch_id → branches(id)
         └─ product_id → products(id)

products (1)
    ↓ ↑
    └─── inventory_items (Many)
    └─── stock_movements (Many)
```

---

## 🔄 Sample Data Included

The `inventory_schema.sql` includes sample data:
- **5 Branches** (Main Branch, Branch A-D)
- **6 Products** (LPG Cylinders, Refills, Accessories)
- **10 Inventory Items** (Stock per branch)
- **6 Stock Movements** (Transaction history)

---

## 📝 Common SQL Queries

### Get All Products
```sql
SELECT * FROM products;
```

### Check Inventory by Branch
```sql
SELECT 
    p.name, 
    b.name as branch, 
    ii.filled_qty, 
    ii.empty_qty, 
    ii.total_qty,
    ii.status
FROM inventory_items ii
JOIN products p ON ii.product_id = p.id
JOIN branches b ON ii.branch_id = b.id;
```

### View Low Stock Alerts
```sql
SELECT * FROM low_stock_alerts;
```

### Get Recent Transactions
```sql
SELECT 
    sm.movement_code,
    sm.action_type,
    p.name as product,
    sm.quantity,
    sm.user_name,
    sm.created_at
FROM stock_movements sm
JOIN products p ON sm.product_id = p.id
ORDER BY sm.created_at DESC
LIMIT 20;
```

---

## 🛡️ Important Notes

1. **Generated Column**: The `total_qty` column in `inventory_items` is automatically calculated. Don't update it manually.

2. **Foreign Keys**: All foreign keys have `ON DELETE CASCADE` or `ON DELETE SET NULL` configured. Be careful when deleting branches or products.

3. **Unique Constraints**: 
   - Each branch can have only one inventory record per product
   - Product codes and branch codes must be unique

4. **Timestamps**: 
   - `created_at` and `updated_at` fields automatically manage timestamps
   - `last_updated` in inventory_items tracks the last stock change

5. **Charset**: Database uses UTF-8 encoding for proper handling of special characters.

---

## 🔐 Database User Permissions (Optional)

For security, create a dedicated database user for the application:

```sql
CREATE USER 'tinandmig_user'@'localhost' IDENTIFIED BY 'secure_password';
GRANT SELECT, INSERT, UPDATE, DELETE ON tinandmig.* TO 'tinandmig_user'@'localhost';
FLUSH PRIVILEGES;
```

Then use `tinandmig_user` in your `config/connect.php`.

---

## ✅ Verification Steps

1. **Test Database Connection**:
   - Open the inventory page and verify no errors appear

2. **Check Sample Data**:
   - Inventory List should show 10 items
   - Product List should show 6 products
   - Low Stock Alerts should show items below minimum

3. **Verify Relationships**:
   ```sql
   SELECT * FROM inventory_items LIMIT 1;
   -- Should show valid product_id and branch_id references
   ```

---

## 🚀 Next Steps

Once the database is set up:
1. Test CRUD operations through the UI
2. Add custom products via "Add Product" button
3. Record stock movements through the system
4. Monitor low stock alerts automatically
5. Export reports for analysis

---

## 📞 Troubleshooting

### Connection Error
- Check MySQL is running
- Verify credentials in `config/connect.php`
- Ensure database name matches

### No Data Displayed
- Verify SQL schema was imported correctly
- Check sample data was inserted
- Review PHP error logs

### Foreign Key Errors
- Ensure branch/product IDs exist before creating inventory items
- Check constraint order when inserting related records

---

**Last Updated**: April 2026  
**Database Version**: 1.0  
**Compatibility**: MySQL 5.7+
