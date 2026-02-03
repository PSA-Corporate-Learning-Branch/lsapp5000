# Container Deployment

This application can be deployed using Podman (or Docker).

## Quick Start

```bash
# Build and run with podman-compose
podman-compose up -d

# Or with docker-compose
docker-compose -f podman-compose.yml up -d
```

The app will be available at http://localhost:8080

## Authentication

The application uses `REMOTE_USER` for authentication (simulating IDIR auth). Set the `DEV_REMOTE_USER` environment variable to authenticate as a specific user:

```bash
# Via environment variable
DEV_REMOTE_USER='IDIR\yourusername' podman-compose up -d

# Or edit podman-compose.yml directly
environment:
  - DEV_REMOTE_USER=IDIR\yourusername
```

The user must exist in the `people` table in the database.

## Manual Build and Run

```bash
# Build the image
podman build -t lsapp .

# Run with authentication
podman run -d \
  --name lsapp \
  -p 8080:80 \
  -e DEV_REMOTE_USER='IDIR\yourusername' \
  -e TZ=America/Vancouver \
  -v lsapp-data:/var/www/data \
  lsapp

# View logs
podman logs -f lsapp

# Stop and remove
podman stop lsapp && podman rm lsapp
```

## Data Persistence

The database and uploaded files are stored in a named volume (`lsapp-data`). This persists across container restarts.

To initialize with seed data, mount your `data/` directory:

```bash
podman run -d \
  --name lsapp \
  -p 8080:80 \
  -e DEV_REMOTE_USER='IDIR\yourusername' \
  -v lsapp-data:/var/www/data \
  -v ./data:/var/www/html/data:ro \
  lsapp
```

## Development Mode

For live code editing during development, mount the source directory:

```bash
podman run -d \
  --name lsapp-dev \
  -p 8080:80 \
  -e DEV_REMOTE_USER='IDIR\yourusername' \
  -v lsapp-data:/var/www/data \
  -v .:/var/www/html:Z \
  lsapp
```

Or uncomment the volume mount in `podman-compose.yml`:

```yaml
volumes:
  - lsapp-data:/var/www/data
  - .:/var/www/html:Z  # Uncomment for live editing
```

## Accessing the Database

```bash
# Open a shell in the container
podman exec -it lsapp bash

# Access SQLite database
sqlite3 /var/www/data/course_management.db
```

## Cleanup

```bash
# Stop and remove container
podman-compose down

# Also remove the data volume (WARNING: deletes all data)
podman-compose down -v
```
