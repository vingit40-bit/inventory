<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>404 - Page Not Found | Tin&mig</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        poppins: ['Poppins', 'sans-serif'],
                    },
                    colors: {
                        primary: '#1877f2',
                        primaryHover: '#166fe5',
                    }
                }
            }
        }
    </script>
    <style>
        * {
            font-family: 'Poppins', sans-serif;
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen flex items-center justify-center p-4 sm:p-6 lg:p-8">
    <div class="text-center max-w-2xl w-full">
        <div class="mb-6 sm:mb-8">
            <h1 class="text-6xl sm:text-7xl md:text-8xl lg:text-9xl font-bold text-primary mb-3 sm:mb-4">404</h1>
            <h2 class="text-xl sm:text-2xl md:text-3xl font-semibold text-gray-800 mb-2">Page Not Found</h2>
            <p class="text-gray-600 text-sm sm:text-base md:text-lg px-2">The page you're looking for doesn't exist or has been moved.</p>
        </div>
        
        <div class="mb-6 sm:mb-8">
            <svg class="w-32 h-32 sm:w-40 sm:h-40 md:w-48 md:h-48 lg:w-56 lg:h-56 mx-auto text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
        </div>
        
        <div class="space-y-3 sm:space-y-4 px-2">
            <a href="../index.php" class="inline-block w-full sm:w-auto px-6 sm:px-8 py-3 bg-primary text-white font-semibold rounded-xl hover:bg-primaryHover transition-all shadow-md hover:shadow-lg text-sm sm:text-base">
                Go to Login Page
            </a>
            <p class="text-gray-500 text-xs sm:text-sm">
                Or contact support if you believe this is an error
            </p>
        </div>
    </div>
</body>
</html>
