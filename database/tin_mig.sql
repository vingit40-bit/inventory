-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Apr 22, 2026 at 03:59 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `tin_mig`
--

-- --------------------------------------------------------

--
-- Table structure for table `branches`
--

CREATE TABLE `branches` (
  `id` int(11) NOT NULL,
  `branch_code` varchar(20) NOT NULL,
  `branch_name` varchar(255) NOT NULL,
  `street_address` varchar(255) NOT NULL,
  `region_code` varchar(10) DEFAULT NULL,
  `region_name` varchar(100) DEFAULT NULL,
  `province_code` varchar(10) DEFAULT NULL,
  `province_name` varchar(100) DEFAULT NULL,
  `city_code` varchar(10) DEFAULT NULL,
  `city_name` varchar(100) DEFAULT NULL,
  `barangay_code` varchar(10) DEFAULT NULL,
  `barangay_name` varchar(100) DEFAULT NULL,
  `contact_number` varchar(50) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `manager_name` varchar(255) DEFAULT NULL,
  `status` enum('active','pending','inactive') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_by` int(11) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `branches`
--

INSERT INTO `branches` (`id`, `branch_code`, `branch_name`, `street_address`, `region_code`, `region_name`, `province_code`, `province_name`, `city_code`, `city_name`, `barangay_code`, `barangay_name`, `contact_number`, `email`, `manager_name`, `status`, `created_at`, `updated_at`, `created_by`, `updated_by`) VALUES
(1, 'BR-001', 'Main Branch', 'hahjdah', '040000000', 'CALABARZON', '041000000', 'Batangas', '041019000', 'Nasugbu', '041019039', 'Pantalan', '09653373227', 'admin@gmail.com', 'josh', 'active', '2026-04-20 02:45:21', '2026-04-20 02:45:21', NULL, NULL),
(2, 'BR-002', 'east branch', 'calayo', '040000000', 'CALABARZON', '041000000', 'Batangas', '041016000', 'Mabini', '041016018', 'Poblacion', '0965775567655', 'admin@gmail.com', 'james Panganiban', 'active', '2026-04-20 05:19:47', '2026-04-20 05:19:47', NULL, NULL),
(3, 'BR-003', 'west branch', 'ilo ilo', '100000000', 'Northern Mindanao', '101800000', 'Camiguin', '101802000', 'Guinsiliban', '101802002', 'Cabuan', '8283272368723', 'eastcashier@gmail.com', 'josh', 'active', '2026-04-20 08:50:23', '2026-04-20 08:50:23', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `expenses`
--

CREATE TABLE `expenses` (
  `id` int(11) NOT NULL,
  `expense_id` varchar(20) NOT NULL,
  `category` varchar(50) NOT NULL,
  `description` text NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `expense_date` date NOT NULL,
  `branch_id` varchar(50) DEFAULT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `expenses`
--

INSERT INTO `expenses` (`id`, `expense_id`, `category`, `description`, `amount`, `expense_date`, `branch_id`, `receipt_path`, `remarks`, `created_by`, `created_at`, `updated_at`) VALUES
(4, 'EXP-20260421-841', 'fuel', 'fsfs', 2232.00, '2026-04-21', NULL, NULL, 'gffffffff', 2, '2026-04-21 01:45:17', '2026-04-21 01:45:17'),
(5, 'EXP-20260421-996', 'fuel', 'fsfs', 2232.00, '2026-04-21', NULL, NULL, 'njkvhjgh', 2, '2026-04-21 01:51:36', '2026-04-21 01:51:36'),
(6, 'EXP-20260421-283', 'fuel', 'fsfs', 2232.00, '2026-04-21', NULL, 'uploads/receipts/69e6d8a21dc58_134146462092239212.jpg', NULL, 2, '2026-04-21 01:53:38', '2026-04-21 01:53:38'),
(7, 'EXP-20260421-985', 'fuel', 'sada', 32.00, '0000-00-00', NULL, NULL, 'adad', 2, '2026-04-21 03:07:26', '2026-04-21 03:07:26'),
(8, 'EXP-20260421-467', 'fuel', 'sfs', 12.00, '2026-04-21', NULL, NULL, 'qeq', 2, '2026-04-21 03:14:16', '2026-04-21 03:14:16'),
(10, 'EXP-20260421-421', 'fuel', 'sfs', 12.00, '2026-04-21', 'BR-001', 'uploads/receipts/69e6ee803fc8f_1776742016.jpg', 'daadadadad', 2, '2026-04-21 03:26:56', '2026-04-21 03:26:56'),
(11, 'EXP-20260421-567', 'fuel', 'sada', 56.00, '2026-04-21', 'BR-002', 'uploads/receipts/69e6eef6524e6_1776742134.png', '6u88', 2, '2026-04-21 03:28:54', '2026-04-21 03:28:54'),
(12, 'EXP-20260422-811', 'motorcycle_repair', 'sfs', 12.00, '2026-04-22', 'BR-002', 'uploads/receipts/69e82ae1408a1_1776823009.jpg', '3535', 2, '2026-04-22 01:56:49', '2026-04-22 01:56:49');

-- --------------------------------------------------------

--
-- Table structure for table `inventory_items`
--

CREATE TABLE `inventory_items` (
  `id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `branch_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `inventory_items`
--

INSERT INTO `inventory_items` (`id`, `product_id`, `branch_id`, `quantity`, `created_at`, `updated_at`) VALUES
(40, 17, 1, 43, '2026-04-20 08:28:33', '2026-04-20 08:28:33'),
(41, 18, 1, 590, '2026-04-20 08:29:33', '2026-04-21 01:23:54'),
(42, 18, 2, 10, '2026-04-20 08:31:34', '2026-04-20 08:31:34'),
(43, 19, 1, 56, '2026-04-20 08:47:39', '2026-04-20 08:47:39');

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category` varchar(100) NOT NULL,
  `brand` varchar(50) DEFAULT 'Tin&Mig',
  `size` varchar(20) DEFAULT 'N/A',
  `type` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `image` varchar(255) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `min_stock` int(11) NOT NULL DEFAULT 50,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`id`, `name`, `category`, `brand`, `size`, `type`, `description`, `image`, `price`, `stock_quantity`, `min_stock`, `created_at`, `updated_at`) VALUES
(17, 'LPG CYLINDERssss', 'LPG Refill', 'Tin&Mig', '2.7kg', 'standard', 'sds', '../assets/uploads/products/product_20260420_102833_f84f491823cc.jpg', 24.00, 43, 13, '2026-04-20 08:28:33', '2026-04-20 08:28:33'),
(18, 'LPG CYLINDER', 'Cylinder Tanks', 'Gasul', '5kg', 'standard', 'jkuuk', '../assets/uploads/products/product_20260420_102933_bd237b358488.jpg', 24.00, 600, 50, '2026-04-20 08:29:33', '2026-04-20 08:29:33'),
(19, 'LPG CYLINDERw', 'LPG Refill', 'Tin&Mig', '11kg', 'standard', 'fer', '../assets/uploads/products/product_20260420_104739_226ef25d9bab.png', 24.00, 56, 50, '2026-04-20 08:47:39', '2026-04-20 08:47:39');

-- --------------------------------------------------------

--
-- Table structure for table `stock_movements`
--

CREATE TABLE `stock_movements` (
  `id` int(11) NOT NULL,
  `action_type` enum('Stock In','Stock Out','Transfer','Adjustment','Repair') NOT NULL DEFAULT 'Transfer',
  `product_id` int(11) NOT NULL,
  `source_branch_id` int(11) DEFAULT NULL,
  `destination_branch_id` int(11) DEFAULT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0,
  `remarks` text DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `user_name` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `stock_movements`
--

INSERT INTO `stock_movements` (`id`, `action_type`, `product_id`, `source_branch_id`, `destination_branch_id`, `quantity`, `remarks`, `user_id`, `user_name`, `created_at`) VALUES
(12, 'Transfer', 18, 1, 2, 10, '', 2, 'Jonelle Mayari', '2026-04-20 08:31:34'),
(13, 'Stock In', 18, NULL, 1, 1, '', 4, 'Everton Avena', '2026-04-21 01:23:47'),
(14, 'Stock Out', 18, 1, NULL, 1, '', 4, 'Everton Avena', '2026-04-21 01:23:54');

-- --------------------------------------------------------

--
-- Table structure for table `transactions`
--

CREATE TABLE `transactions` (
  `id` int(11) NOT NULL,
  `transaction_id` varchar(50) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `customer_name` varchar(255) DEFAULT NULL,
  `subtotal` decimal(10,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `payment_type` enum('cash','ewallet','split','credit') NOT NULL DEFAULT 'cash',
  `payment_details` text DEFAULT NULL,
  `order_notes` text DEFAULT NULL,
  `discount_reason` text DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transactions`
--


-- --------------------------------------------------------

--
-- Table structure for table `transaction_items`
--

CREATE TABLE `transaction_items` (
  `id` int(11) NOT NULL,
  `transaction_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `subtotal` decimal(10,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transaction_items`
--


-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','officestaff','cashier') NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `email`, `password`, `role`, `first_name`, `last_name`, `phone`, `branch_id`, `is_active`, `created_at`, `updated_at`) VALUES
(2, 'admin@gmail.com', '$2y$10$MNIov0Moi0UrsWeXmQ04Red/kqScLEXmu66Xq1tPztR0YjxaKxGmC', 'admin', 'Jonelle', 'Mayari', '09653373227', 1, 1, '2026-04-20 02:45:36', '2026-04-20 02:45:36'),
(3, 'officestaff@gmail.com', '$2y$10$CcnvKIFSaVjQqGxOaaMtkOKtMD86i2v/djVvb9aKnKP24fneVjWxG', 'officestaff', 'Jericho', 'Pel', '09653373227', 1, 1, '2026-04-20 03:52:40', '2026-04-20 03:52:40'),
(4, 'cashier@gmail.com', '$2y$10$olf9gTnk5QM5oBs7EqIcSuuBMap2SLlppm/HZYZNlK9v1vl7thCIK', 'cashier', 'Everton', 'Avena', '09653373227', 1, 1, '2026-04-20 03:54:14', '2026-04-20 03:54:14'),
(5, 'eastcashier@gmail.com', '$2y$10$7328ddyE10CZ6NFOeDpyh.6mQZvVyTnaDz/kNdwAG91YzJtNmnB0W', 'cashier', 'James', 'Panganiban', '09653373227', 2, 1, '2026-04-20 05:20:52', '2026-04-20 08:43:06');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `branches`
--
ALTER TABLE `branches`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `branch_code` (`branch_code`),
  ADD KEY `idx_branch_status` (`status`),
  ADD KEY `idx_branch_code` (`branch_code`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `expenses`
--
ALTER TABLE `expenses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `expense_id` (`expense_id`),
  ADD KEY `idx_category` (`category`),
  ADD KEY `idx_date` (`expense_date`),
  ADD KEY `idx_branch` (`branch_id`),
  ADD KEY `fk_expense_creator` (`created_by`);

--
-- Indexes for table `inventory_items`
--
ALTER TABLE `inventory_items`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_product_branch` (`product_id`,`branch_id`),
  ADD KEY `idx_inventory_branch` (`branch_id`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_product_category` (`category`),
  ADD KEY `idx_product_type` (`type`);

--
-- Indexes for table `stock_movements`
--
ALTER TABLE `stock_movements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_movements_product` (`product_id`),
  ADD KEY `idx_movements_source_branch` (`source_branch_id`),
  ADD KEY `idx_movements_destination_branch` (`destination_branch_id`);

--
-- Indexes for table `transactions`
--
ALTER TABLE `transactions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `transaction_id` (`transaction_id`),
  ADD KEY `idx_transactions_customer` (`customer_id`),
  ADD KEY `idx_transactions_branch` (`branch_id`),
  ADD KEY `idx_transactions_created_by` (`created_by`),
  ADD KEY `idx_transactions_date` (`created_at`),
  ADD KEY `idx_transactions_payment_type` (`payment_type`);

--
-- Indexes for table `transaction_items`
--
ALTER TABLE `transaction_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_transaction_items_transaction` (`transaction_id`),
  ADD KEY `idx_transaction_items_product` (`product_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `branch_id` (`branch_id`),
  ADD KEY `idx_users_email` (`email`),
  ADD KEY `idx_users_role` (`role`),
  ADD KEY `idx_users_active` (`is_active`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `branches`
--
ALTER TABLE `branches`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `expenses`
--
ALTER TABLE `expenses`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `inventory_items`
--
ALTER TABLE `inventory_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=20;

--
-- AUTO_INCREMENT for table `stock_movements`
--
ALTER TABLE `stock_movements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `transactions`
--
ALTER TABLE `transactions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `transaction_items`
--
ALTER TABLE `transaction_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `expenses`
--
ALTER TABLE `expenses`
  ADD CONSTRAINT `fk_expense_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `inventory_items`
--
ALTER TABLE `inventory_items`
  ADD CONSTRAINT `fk_inventory_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_inventory_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `stock_movements`
--
ALTER TABLE `stock_movements`
  ADD CONSTRAINT `fk_movements_destination_branch` FOREIGN KEY (`destination_branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_movements_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_movements_source_branch` FOREIGN KEY (`source_branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `transactions`
--
ALTER TABLE `transactions`
  ADD CONSTRAINT `fk_transactions_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_transactions_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_transactions_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
--
-- Table structure for table `discounts`
--

CREATE TABLE `discounts` (
  `id` int(11) NOT NULL,
  `discount_name` varchar(100) NOT NULL,
  `discount_type` enum('percentage','fixed') NOT NULL DEFAULT 'percentage',
  `discount_value` decimal(10,2) NOT NULL DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `requires_id` tinyint(1) NOT NULL DEFAULT 0,
  `id_type_required` enum('PWD','Senior','Any','None') DEFAULT 'None',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for table `discounts`
--
ALTER TABLE `discounts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `created_by` (`created_by`);

--
-- AUTO_INCREMENT for table `discounts`
--
ALTER TABLE `discounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for table `discounts`
--
ALTER TABLE `discounts`
  ADD CONSTRAINT `fk_discounts_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `transaction_items`
--
ALTER TABLE `transaction_items`
  ADD CONSTRAINT `fk_transaction_items_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_transaction_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
