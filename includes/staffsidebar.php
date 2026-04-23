<!-- Sidebar -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<aside id="sidebar" class="fixed lg:static inset-y-0 left-0 w-64 bg-white shadow-lg flex-shrink-0 flex flex-col transition-all duration-300 z-50 lg:z-20 -translate-x-full lg:translate-x-0">
    <!-- Logo -->
    <div class="p-5 border-b border-gray-100">
        <div class="flex items-center space-x-3">
            <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="w-10 h-10 object-contain">
            <div>
                <h1 class="text-lg font-bold text-gray-800">Tin&mig</h1>
                <p class="text-xs text-gray-500">Office Staff</p>
            </div>
        </div>
    </div>

    <!-- Navigation -->
    <nav class="flex-1 p-4 space-y-1">
        <a href="staffdb.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'staffdb.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path>
            </svg>
            Dashboard
        </a>
        <a href="inventorymonitoring.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'inventorymonitoring.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
            </svg>
            Inventory Monitoring
        </a>
        <a href="backofficeorders.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'backofficeorders.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>
            </svg>
            Orders (Back Office)
        </a>
        <a href="staffreports.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'staffreports.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
            </svg>
            Reports
        </a>
        <a href="staffcustomers.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'staffcustomers.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>
            </svg>
            Customers
        </a>
        <a href="staffemployees.php" class="sidebar-link <?php echo basename($_SERVER['PHP_SELF']) == 'staffemployees.php' ? 'active' : ''; ?> flex items-center px-4 py-2.5 rounded-xl text-sm font-medium text-gray-600 transition-all duration-200">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
            </svg>
            Employees
        </a>
    </nav>

    <!-- Logout -->
    <div class="p-4 border-t border-gray-100 mt-auto">
        <a href="../features/logout.php" class="sidebar-link flex items-center px-4 py-3 rounded-xl text-sm font-medium text-red-600 transition-all duration-200 hover:bg-red-50">
            <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
            </svg>
            Logout
        </a>
    </div>
</aside>

<script>
    // Logout confirmation
    document.querySelector('a[href="../features/logout.php"]').addEventListener('click', function(e) {
        e.preventDefault();
        Swal.fire({
            title: 'Logout?',
            text: 'Are you sure you want to logout?',
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#dc2626',
            cancelButtonColor: '#1877f2',
            confirmButtonText: 'Yes, logout!',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = '../features/logout.php';
            }
        });
    });
</script>
