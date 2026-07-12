-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: May 07, 2026 at 11:19 AM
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
-- Table structure for table `attendance`
--

CREATE TABLE `attendance` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `time_in` time DEFAULT NULL,
  `time_in_latitude` decimal(10,8) DEFAULT NULL,
  `time_in_longitude` decimal(11,8) DEFAULT NULL,
  `time_in_location_text` varchar(255) DEFAULT NULL,
  `time_in_branch_id` int(11) DEFAULT NULL,
  `time_in_branch_name` varchar(255) DEFAULT NULL,
  `time_out` time DEFAULT NULL,
  `time_out_latitude` decimal(10,8) DEFAULT NULL,
  `time_out_longitude` decimal(11,8) DEFAULT NULL,
  `time_out_location_text` varchar(255) DEFAULT NULL,
  `time_out_branch_id` int(11) DEFAULT NULL,
  `time_out_branch_name` varchar(255) DEFAULT NULL,
  `location_barangay` varchar(255) DEFAULT NULL,
  `status` enum('present','late','absent') DEFAULT 'present',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `attendance`
--

INSERT INTO `attendance` (`id`, `user_id`, `date`, `time_in`, `time_in_latitude`, `time_in_longitude`, `time_in_location_text`, `time_in_branch_id`, `time_in_branch_name`, `time_out`, `time_out_latitude`, `time_out_longitude`, `time_out_location_text`, `time_out_branch_id`, `time_out_branch_name`, `location_barangay`, `status`, `created_at`, `updated_at`) VALUES
(6, 13, '2026-04-26', '11:32:09', 14.10152100, 120.62745900, 'Nasugbu Road, Kawayan Cove, Nasugbu, Batangas', 1, 'Main Branch', NULL, NULL, NULL, NULL, NULL, NULL, 'Kawayan Cove', 'present', '2026-04-26 03:32:09', '2026-04-26 03:32:09');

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
  `branch_latitude` decimal(10,8) DEFAULT NULL,
  `branch_longitude` decimal(11,8) DEFAULT NULL,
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

INSERT INTO `branches` (`id`, `branch_code`, `branch_name`, `street_address`, `region_code`, `region_name`, `province_code`, `province_name`, `city_code`, `city_name`, `barangay_code`, `barangay_name`, `branch_latitude`, `branch_longitude`, `contact_number`, `email`, `manager_name`, `status`, `created_at`, `updated_at`, `created_by`, `updated_by`) VALUES
(6, 'BR-006', 'Main Branch', 'Margarita Street', '040000000', 'CALABARZON', '041000000', 'Batangas', '041019000', 'Nasugbu', '041019009', 'Barangay 4 (Pob.)', 14.07127300, 120.63439400, '8283272368723', 'Rubenhood@gmail.com', 'ian', 'active', '2026-04-28 08:06:12', '2026-04-28 08:06:12', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `branch_expenses`
--

CREATE TABLE `branch_expenses` (
  `id` int(11) NOT NULL,
  `expense_id` varchar(20) NOT NULL,
  `category` varchar(50) NOT NULL,
  `description` text NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `expense_date` date NOT NULL,
  `branch_id` varchar(50) NOT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  `verification_notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `branch_expenses`
--

INSERT INTO `branch_expenses` (`id`, `expense_id`, `category`, `description`, `amount`, `expense_date`, `branch_id`, `receipt_path`, `remarks`, `status`, `created_by`, `created_at`, `updated_at`, `verified_by`, `verified_at`, `verification_notes`) VALUES
(5, 'BRX202616B64C', 'cash_advance', 'daddd', 1000.00, '2026-05-05', '6', NULL, '', 'approved', 4, '2026-05-05 07:17:53', '2026-05-05 07:18:28', NULL, NULL, NULL),
(6, 'BRX2026E6796A', 'branch_electric', 'daddd', 12.00, '2026-05-05', '6', NULL, '', 'pending', 4, '2026-05-05 07:23:58', '2026-05-05 07:23:58', NULL, NULL, NULL),
(7, 'BRX2026210DB8', 'branch_electric', 'eqeq', 231.00, '2026-05-05', '6', 'uploads/branch_expenses/receipt_BRX2026210DB8_1777966050.jpg', '', 'pending', 4, '2026-05-05 07:27:30', '2026-05-05 07:27:30', NULL, NULL, NULL),
(8, 'BRX2026F01269', 'branch_electric', 'dsfsfs', 122.00, '2026-05-05', '6', 'uploads/branch_expenses/receipt_BRX2026F01269_1777966111.jpg', '', 'pending', 4, '2026-05-05 07:28:31', '2026-05-05 08:01:24', NULL, NULL, NULL),
(9, 'BRX202623DC6E', 'cash_advance', 'dsndd', 1000.00, '2026-05-06', '6', NULL, '', 'pending', 4, '2026-05-06 01:28:50', '2026-05-06 01:28:50', NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `customers`
--

CREATE TABLE `customers` (
  `id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `customers`
--

INSERT INTO `customers` (`id`, `name`, `phone`, `address`, `created_at`, `updated_at`, `is_active`) VALUES
(20, 'Ian Go', '965775567655', 'Margarita Street', '2026-05-04 01:37:14', '2026-05-04 01:37:14', 1);

-- --------------------------------------------------------

--
-- Table structure for table `discounts`
--

CREATE TABLE `discounts` (
  `id` int(11) NOT NULL,
  `discount_name` varchar(100) NOT NULL,
  `discount_type` enum('percentage','fixed') NOT NULL DEFAULT 'percentage',
  `discount_value` decimal(10,2) NOT NULL,
  `description` text DEFAULT NULL,
  `requires_id` tinyint(1) DEFAULT 0,
  `id_type_required` varchar(50) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `discounts`
--

INSERT INTO `discounts` (`id`, `discount_name`, `discount_type`, `discount_value`, `description`, `requires_id`, `id_type_required`, `is_active`, `created_by`, `created_at`, `updated_at`) VALUES
(2, 'SENIOR CITIZEN DISCOUNT', 'fixed', 67.00, '', 1, 'PWD', 1, 2, '2026-05-04 01:38:46', '2026-05-04 01:38:46');

-- --------------------------------------------------------

--
-- Table structure for table `employee_loans`
--

CREATE TABLE `employee_loans` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `loan_type` enum('cash_advance','pagibig','sss') NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `remaining_amount` decimal(10,2) NOT NULL,
  `monthly_deduction` decimal(10,2) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `status` enum('active','completed','cancelled') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `inventory_items`
--

CREATE TABLE `inventory_items` (
  `id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `branch_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0,
  `filled_quantity` int(11) NOT NULL DEFAULT 0,
  `empty_quantity` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `inventory_items`
--

INSERT INTO `inventory_items` (`id`, `product_id`, `branch_id`, `quantity`, `filled_quantity`, `empty_quantity`, `created_at`, `updated_at`) VALUES
(144, 55, 6, 169, 82, 87, '2026-04-30 07:51:04', '2026-05-05 07:17:31'),
(146, 56, 6, 161, 111, 50, '2026-05-04 01:18:57', '2026-05-04 01:37:18'),
(152, 57, 6, 0, 0, 0, '2026-05-05 02:00:26', '2026-05-05 02:00:26');

-- --------------------------------------------------------

--
-- Table structure for table `payroll_records`
--

CREATE TABLE `payroll_records` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `cutoff_start` date NOT NULL,
  `cutoff_end` date NOT NULL,
  `days_worked` decimal(5,2) DEFAULT 0.00,
  `daily_rate` decimal(10,2) NOT NULL,
  `basic_pay` decimal(10,2) DEFAULT 0.00,
  `overtime_hours` decimal(5,2) DEFAULT 0.00,
  `overtime_pay` decimal(10,2) DEFAULT 0.00,
  `holiday_pay` decimal(10,2) DEFAULT 0.00,
  `allowance` decimal(10,2) DEFAULT 0.00,
  `gross_pay` decimal(10,2) DEFAULT 0.00,
  `sss_deduction` decimal(10,2) DEFAULT 0.00,
  `philhealth_deduction` decimal(10,2) DEFAULT 0.00,
  `pagibig_deduction` decimal(10,2) DEFAULT 0.00,
  `late_deduction` decimal(10,2) DEFAULT 0.00,
  `cash_advance_deduction` decimal(10,2) DEFAULT 0.00,
  `pagibig_loan_deduction` decimal(10,2) DEFAULT 0.00,
  `sss_loan_deduction` decimal(10,2) DEFAULT 0.00,
  `total_deductions` decimal(10,2) DEFAULT 0.00,
  `net_pay` decimal(10,2) DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
  `variant_type` varchar(50) DEFAULT 'Pull-Valve',
  `description` text DEFAULT NULL,
  `image` varchar(255) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `empty_stock_quantity` int(11) NOT NULL DEFAULT 0,
  `filled_stock_quantity` int(11) NOT NULL DEFAULT 0,
  `empty_min_stock` int(11) NOT NULL DEFAULT 0,
  `filled_min_stock` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`id`, `name`, `category`, `brand`, `size`, `variant_type`, `description`, `image`, `price`, `stock_quantity`, `empty_stock_quantity`, `filled_stock_quantity`, `empty_min_stock`, `filled_min_stock`, `created_at`, `updated_at`) VALUES
(55, '50kg LPG Cylinder', 'Cylinder Tanks', 'Tin&Mig Gas', '50kg', 'Pull-Valve', '', NULL, 1000.00, 169, 87, 82, 0, 0, '2026-04-30 07:47:01', '2026-05-05 07:17:31'),
(56, '50kg LPG Cylinder', 'Cylinder Tanks', 'Tin&Mig Gas', '50kg', 'Pull-Valve', '', NULL, 1455.00, 161, 50, 111, 0, 0, '2026-04-30 08:20:07', '2026-05-04 01:37:18'),
(57, '22kg LPG Cylinder', 'Cylinder Tanks', 'Tin&Mig Gas', '22kg', 'Pull-Valve', '', NULL, 2323.00, 0, 0, 0, 0, 0, '2026-05-05 02:00:26', '2026-05-05 02:00:26');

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
(94, 'Stock In', 55, NULL, 6, 200, '[Empty: 100, Filled: 100] Type: Cylinder Tanks | Brand: Tin&Mig Gas | Variant: Pull-Valve | Size: 50kg | Source: Warehouse Supplier | DateTime: 2026-04-30 15:50:48', 4, 'Everton Avena', '2026-04-30 07:51:04'),
(95, 'Stock In', 56, NULL, 6, 161, '[Empty: 45, Filled: 116] Type: Cylinder Tanks | Brand: Tin&Mig Gas | Variant: Pull-Valve | Size: 50kg | Source: Warehouse Supplier | DateTime: 2026-05-04 09:18:48', 4, 'Everton Avena', '2026-05-04 01:18:57'),
(96, 'Transfer', 55, 6, NULL, 25, '[Empty: 13, Filled: 12] Type: Cylinder Tanks | Brand: Tin&Mig Gas | Variant: Pull-Valve | Size: 50kg | Source: Tin&Mig Branch | DateTime: 2026-05-04 09:32:14 | SourceBranchId: 2', 4, 'Everton Avena', '2026-05-04 01:32:31'),
(97, 'Stock Out', 56, 6, NULL, 5, 'POS Transaction #TXN-001 | Product: 50kg LPG Cylinder | Workflow: Refill Only | Filled cylinders decreased by 5', 11, 'Jonelle cashier1@gmail.com', '2026-05-04 01:37:18'),
(98, 'Stock In', 56, NULL, 6, 5, 'POS Transaction #TXN-001 | Product: 50kg LPG Cylinder | Workflow: Refill Only | Empty cylinders increased by 5', 11, 'Jonelle cashier1@gmail.com', '2026-05-04 01:37:18'),
(99, 'Stock Out', 55, 6, NULL, 4, 'POS Transaction #TXN-002 | Product: 50kg LPG Cylinder | Workflow: Buy Tank + Refill | Filled cylinders decreased by 4 | Empty cylinders unchanged', 4, 'Everton Avena', '2026-05-04 03:08:19'),
(100, 'Stock Out', 55, 6, NULL, 2, 'POS Transaction #TXN-003 | Product: 50kg LPG Cylinder | Workflow: Buy Tank + Refill | Filled cylinders decreased by 2 | Empty cylinders unchanged', 4, 'Everton Avena', '2026-05-05 07:17:31');

-- --------------------------------------------------------

--
-- Table structure for table `transactions`
--

CREATE TABLE `transactions` (
  `id` int(11) NOT NULL,
  `transaction_id` varchar(50) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `subtotal` decimal(10,2) DEFAULT 0.00,
  `discount_amount` decimal(10,2) DEFAULT 0.00,
  `total_amount` decimal(10,2) NOT NULL,
  `payment_type` varchar(50) DEFAULT NULL,
  `payment_details` text DEFAULT NULL,
  `order_notes` text DEFAULT NULL,
  `discount_reason` varchar(255) DEFAULT NULL,
  `payment_proof_path` varchar(255) DEFAULT NULL,
  `discount_id_path` varchar(255) DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `transactions`
--

INSERT INTO `transactions` (`id`, `transaction_id`, `customer_id`, `subtotal`, `discount_amount`, `total_amount`, `payment_type`, `payment_details`, `order_notes`, `discount_reason`, `payment_proof_path`, `discount_id_path`, `branch_id`, `created_by`, `created_at`) VALUES
(32, 'TXN-001', 20, 7275.00, 0.00, 7275.00, 'cash', '{\"cash\":9999}', '', '', NULL, NULL, 6, 11, '2026-05-04 01:37:18'),
(33, 'TXN-002', 20, 4000.00, 0.00, 4000.00, 'paid', '{\"customer_name\":\"\",\"payment_amount\":4000,\"payment_method\":\"cash\",\"payment_notes\":\"\",\"payment_date\":\"2026-05-06 03:30:43\",\"cashier_name\":\"Everton Avena\",\"status\":\"paid\"}', '', '', NULL, NULL, 6, 4, '2026-05-04 03:08:19'),
(34, 'TXN-003', 20, 2000.00, 0.00, 1000.00, 'cash', '{\"cash\":3000}', '', '', NULL, NULL, 6, 4, '2026-05-05 07:17:31');

-- --------------------------------------------------------

--
-- Table structure for table `transaction_items`
--

CREATE TABLE `transaction_items` (
  `id` int(11) NOT NULL,
  `transaction_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `price` decimal(10,2) NOT NULL,
  `subtotal` decimal(10,2) NOT NULL,
  `transaction_mode` varchar(50) DEFAULT NULL,
  `transaction_label` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `transaction_items`
--

INSERT INTO `transaction_items` (`id`, `transaction_id`, `product_id`, `quantity`, `price`, `subtotal`, `transaction_mode`, `transaction_label`, `created_at`) VALUES
(39, 32, 56, 5, 1455.00, 7275.00, 'refill_only', 'Refill Only', '2026-05-04 01:37:18'),
(40, 33, 55, 4, 1000.00, 4000.00, 'buy_tank_refill', 'Buy Tank + Refill', '2026-05-04 03:08:19'),
(41, 34, 55, 2, 1000.00, 2000.00, 'buy_tank_refill', 'Buy Tank + Refill', '2026-05-05 07:17:31');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','officestaff','cashier','it','rider','driver','helper','maintenance') NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `salary` decimal(10,2) DEFAULT 0.00,
  `allowance` decimal(10,2) DEFAULT 0.00,
  `qr_code` varchar(255) DEFAULT NULL,
  `branch_id` int(11) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sss_number` varchar(20) DEFAULT NULL,
  `philhealth_number` varchar(20) DEFAULT NULL,
  `pagibig_number` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `email`, `password`, `role`, `first_name`, `last_name`, `phone`, `salary`, `allowance`, `qr_code`, `branch_id`, `is_active`, `created_at`, `updated_at`, `sss_number`, `philhealth_number`, `pagibig_number`) VALUES
(2, 'admin@gmail.com', '$2y$10$MNIov0Moi0UrsWeXmQ04Red/kqScLEXmu66Xq1tPztR0YjxaKxGmC', 'admin', 'Alvin', 'Panganiban', '965775567655', 0.00, 0.00, NULL, NULL, 1, '2026-04-20 02:45:36', '2026-05-05 07:30:24', NULL, NULL, NULL),
(3, 'officestaff@gmail.com', '$2y$10$CcnvKIFSaVjQqGxOaaMtkOKtMD86i2v/djVvb9aKnKP24fneVjWxG', 'officestaff', 'Jericho', 'Pel', '09653373227', 0.00, 0.00, NULL, NULL, 1, '2026-04-20 03:52:40', '2026-04-20 03:52:40', NULL, NULL, NULL),
(4, 'cashier@gmail.com', '$2y$10$olf9gTnk5QM5oBs7EqIcSuuBMap2SLlppm/HZYZNlK9v1vl7thCIK', 'cashier', 'Everton', 'Avena', '09653373227', 0.00, 0.00, NULL, NULL, 1, '2026-04-20 03:54:14', '2026-04-20 03:54:14', NULL, NULL, NULL),
(5, 'eastcashier@gmail.com', '$2y$10$7328ddyE10CZ6NFOeDpyh.6mQZvVyTnaDz/kNdwAG91YzJtNmnB0W', 'cashier', 'James', 'Panganiban', '09653373227', 0.00, 0.00, NULL, NULL, 1, '2026-04-20 05:20:52', '2026-04-20 08:43:06', NULL, NULL, NULL),
(11, 'cashier1@gmail.com', '$2y$10$NZZUFeHAw.l0qP6Y95q9k.cSHOCl5GyEuBbzOyiMzT9FdN0EJ/Dhu', 'cashier', 'Jonelle', 'cashier1@gmail.com', '8283272368723', 34234342.00, 0.00, 'EMP-JONELLE-CASHIER1-GMAIL-COM-1C5148', NULL, 1, '2026-04-24 06:08:50', '2026-04-24 06:08:50', NULL, NULL, NULL),
(12, 'cashier123@gmail.com', '$2y$10$SZGpC0Ry0GsnX4UIsI2Kju1unyCSyLoaWfQs0EnJOsQiLGljdhv5.', 'cashier', 'Jonelle', 'Mayari', '8283272368723', 34234342.00, 0.00, 'EMP-JONELLE-MAYARI-A32264', NULL, 1, '2026-04-24 06:10:08', '2026-04-24 06:10:08', NULL, NULL, NULL),
(13, 'jonelle.mayaris.rider@tinmig.local', '$2y$10$5/fP6LPNd1fvc80ukz0Pge18IuB1TdAXI5UOddJFYYk98h57F1aoK', 'rider', 'Jonelle', 'Mayaris', '8283272368723', 34234342.00, 0.00, 'EMP-JONELLE-MAYARIS-FEF931', NULL, 1, '2026-04-24 06:10:30', '2026-04-24 06:10:30', NULL, NULL, NULL),
(14, 'cashier1234@gmail.com', '$2y$10$tqEsFCVNnkTMYnYZ0.03zO.YMSWgQcbNnHsnpT703lLSyourCwMPG', 'cashier', 'Alvins', 'Panganibans', '965775567655', 100.00, 0.00, 'EMP-ALVINS-PANGANIBANS-6AF6EF', NULL, 1, '2026-04-26 08:58:02', '2026-04-26 08:58:02', NULL, NULL, NULL),
(15, 'jonelle.admin.gmail.com.rider@tinmig.local', '$2y$10$1QP7HY/xGa88hZn9VB.nwugsudKQgxFFt/z3LeS2eFXZ.kvQF4Wyu', 'rider', 'Jonelle', 'admin@gmail.com', '8283272368723', 1000.00, 456.00, 'EMP-JONELLE-ADMIN-GMAIL-COM-BE13DC', NULL, 1, '2026-05-04 09:14:51', '2026-05-04 09:14:51', NULL, NULL, NULL),
(16, 'jericho.pel.driver@tinmig.local', '$2y$10$11XnqAMdEJU.iZNsP/rcwecuQhejD93bCJ3BtudLxQbhhWhDMFXx6', 'driver', 'jericho', 'Pel', '09653373227', 695.00, 0.00, 'EMP-JERICHO-PEL-F38356', NULL, 1, '2026-05-06 06:51:22', '2026-05-06 06:51:22', NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `user_preferences`
--

CREATE TABLE `user_preferences` (
  `user_id` int(11) NOT NULL,
  `email_notifications` tinyint(1) DEFAULT 1,
  `inventory_alerts` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `user_preferences`
--

INSERT INTO `user_preferences` (`user_id`, `email_notifications`, `inventory_alerts`) VALUES
(1, 1, 1),
(2, 1, 0);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `attendance`
--
ALTER TABLE `attendance`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_date` (`date`),
  ADD KEY `idx_user_date` (`user_id`,`date`);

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
-- Indexes for table `branch_expenses`
--
ALTER TABLE `branch_expenses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `expense_id` (`expense_id`),
  ADD KEY `idx_category` (`category`),
  ADD KEY `idx_date` (`expense_date`),
  ADD KEY `idx_branch` (`branch_id`),
  ADD KEY `idx_status` (`status`);

--
-- Indexes for table `customers`
--
ALTER TABLE `customers`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `discounts`
--
ALTER TABLE `discounts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `employee_loans`
--
ALTER TABLE `employee_loans`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_loan` (`user_id`,`status`);

--
-- Indexes for table `inventory_items`
--
ALTER TABLE `inventory_items`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_product_branch` (`product_id`,`branch_id`),
  ADD KEY `idx_inventory_branch` (`branch_id`);

--
-- Indexes for table `payroll_records`
--
ALTER TABLE `payroll_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_cutoff` (`user_id`,`cutoff_start`,`cutoff_end`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_product_category` (`category`);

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
  ADD KEY `idx_transaction_customer` (`customer_id`),
  ADD KEY `idx_transaction_branch` (`branch_id`),
  ADD KEY `idx_transaction_created_by` (`created_by`);

--
-- Indexes for table `transaction_items`
--
ALTER TABLE `transaction_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_transaction_item_transaction` (`transaction_id`),
  ADD KEY `idx_transaction_item_product` (`product_id`);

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
-- Indexes for table `user_preferences`
--
ALTER TABLE `user_preferences`
  ADD PRIMARY KEY (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `attendance`
--
ALTER TABLE `attendance`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `branches`
--
ALTER TABLE `branches`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `branch_expenses`
--
ALTER TABLE `branch_expenses`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `customers`
--
ALTER TABLE `customers`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=21;

--
-- AUTO_INCREMENT for table `discounts`
--
ALTER TABLE `discounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `employee_loans`
--
ALTER TABLE `employee_loans`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `inventory_items`
--
ALTER TABLE `inventory_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=155;

--
-- AUTO_INCREMENT for table `payroll_records`
--
ALTER TABLE `payroll_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=58;

--
-- AUTO_INCREMENT for table `stock_movements`
--
ALTER TABLE `stock_movements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=101;

--
-- AUTO_INCREMENT for table `transactions`
--
ALTER TABLE `transactions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=35;

--
-- AUTO_INCREMENT for table `transaction_items`
--
ALTER TABLE `transaction_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=42;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- Constraints for dumped tables
--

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
  ADD CONSTRAINT `fk_transaction_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_transaction_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_transaction_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `transaction_items`
--
ALTER TABLE `transaction_items`
  ADD CONSTRAINT `fk_transaction_item_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_transaction_item_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
