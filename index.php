<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NEXUS</title>
    <!---ICON--->
    <script src="https://kit.fontawesome.com/92cde7fc6f.js" crossorigin="anonymous"></script>
    <link rel="icon" type="image/x-icon" href="assets/RESONO_logo.ico">
    <!---BOOTSTRAP--->
    <link rel="stylesheet" href="node_modules/bootstrap/dist/css/bootstrap.min.css" />
    <script src="node_modules/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.6.0/jquery.min.js"></script>
    <!---FONT--->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans:ital,wght@0,300..800;1,300..800&display=swap" rel="stylesheet">
    <!----AOS LIBRARY---->
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <!---CSS--->
    <link rel="stylesheet" href="css/global.css">
    <link rel="stylesheet" href="css/index.css">

</head>

<body>


    <div class="login-page">

        <!-- LEFT BRANDING PANEL -->
        <div class="login-branding">
            <div class="branding-content">

                <img
                    src="assets/RESONO_plus_edited.png"
                    alt="Resono"
                    class="branding-logo">

                <h1>
                    <span class="plus-letter">P</span>rotocol
                    <span class="separator">|</span>
                    <span class="plus-letter">L</span>evel-<span class="plus-letter">U</span>p
                    <span class="separator">|</span>
                    <span class="plus-letter">S</span>cale
                </h1>

                <p>
                    Manage your work, track your progress,
                    and stay connected with your team.
                </p>

            </div>

            <div class="branding-footer">
                <span>© 2026 Resono</span>
            </div>
        </div>


        <!-- RIGHT LOGIN PANEL -->
        <div class="login-panel">

            <div class="login-card" data-aos="fade-up">

                <!-- Logo shown only on mobile -->
                <div class="login-mobile-logo">
                    <img src="assets/RESONO_plus_edited.png" alt="Resono" />
                </div>

                <div class="login-header text-center">
                    <h2>Welcome back</h2>
                    <p>Sign in to continue to your account.</p>
                </div>

                <form id="loginForm">

                    <!-- EMAIL -->
                    <div class="mb-3">
                        <label for="email" class="form-label">
                            Email address
                        </label>

                        <input
                            type="email"
                            class="form-control"
                            id="email"
                            name="email"
                            placeholder="you@example.com"
                            required />
                    </div>


                    <!-- PASSWORD -->
                    <div class="mb-3">

                        <label for="password" class="form-label">
                            Password
                        </label>

                        <div class="input-group">

                            <input
                                type="password"
                                class="form-control"
                                id="password"
                                name="password"
                                placeholder="Enter your password"
                                required />

                            <span
                                class="input-group-text toggle-password"
                                onclick="togglePassword('password')">

                                <i class="fa-solid fa-eye-slash"></i>

                            </span>

                        </div>

                    </div>


                    <!-- LOGIN -->
                    <button
                        type="submit"
                        class="btn-login w-100">

                        Login

                    </button>

                </form>

                <div
                    id="loginError"
                    class="text-danger text-center mt-3"
                    style="display: none;">
                </div>

            </div>

        </div>

    </div>


    <!---JS LINKS HERE--->
    <script src="js/js-session/login.js"></script>
    <script src="js/toggle-password.js"></script>


    <!-- AOS JS -->
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
    <script>
        AOS.init({
            offset: 100, // Start animation 100px before the section is in view
            duration: 800, // Animation duration in milliseconds
            easing: 'ease-in-out', // Smooth transition effect
        });
    </script>

</body>

</html>