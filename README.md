# LSAPP Project

This project contains two applications:

## Structure

```
lsapp-5000/
├── lsapp/           # Admin side - course management system
├── learning/        # Public side - learning portal (coming soon)
└── dev_router.php   # Development router
```

## Development Server

Start the development server from the root directory:

```bash
php -S localhost:8383 dev_router.php
```

## Access Points

- **Root**: http://localhost:8383/ - Shows links to both applications
- **Admin Side (lsapp)**: http://localhost:8383/lsapp - Full course management system
- **Public Side (learning)**: http://localhost:8383/learning - Public learning portal

## How It Works

The `dev_router.php` file:
1. Routes requests to the appropriate application directory (`/lsapp` or `/learning`)
2. Changes the working directory to the app folder so relative paths work correctly
3. Handles static files (CSS, JS, images) from within each app directory
4. Simulates REMOTE_USER authentication for development

## Path Updates

All navigation links and static resources have been updated to include the `/lsapp` prefix:
- Navigation menu links (header.php) now use `/lsapp/page.php` format
- CSS and static assets are served from `/lsapp/styles/` and `/lsapp/uploads/`
- Internal application links use relative paths and work within the `/lsapp` context

## Environment Variables

Set the development user:
```bash
DEV_USER="IDIR\username" php -S localhost:8383 dev_router.php
```

Default user: `IDIR\ahaggett`
