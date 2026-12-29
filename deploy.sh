#!/bin/sh

# On s'arrête immédiatement si une commande échoue
set -e

echo "🚀 Starting Laravel production setup..."

# 1. Gestion des caches Laravel
php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 2. Exécution des migrations sur ton cluster TiDB Cloud
echo "🗄️ Running database migrations..."
php artisan migrate --force

# 3. Créer le lien symbolique storage (nécessaire pour les images)
echo "🔗 Creating storage symbolic link..."
php artisan storage:link

# 4. S'assurer que les catégories par défaut existent
echo "📂 Ensuring default categories exist..."
php artisan categories:ensure

# 4. Générer le compte admin AUTOMATIQUEMENT (Avant de lancer le serveur)
echo "👤 Creating administrative account..."
php artisan make:admin

echo "✅ Optimization and migrations completed!"
echo "🌐 Starting Laravel web server..."

# 4. CRUCIAL : Lancer le serveur au premier plan avec 4 workers pour servir images et requêtes en parallèle
export PHP_CLI_SERVER_WORKERS=4
php artisan serve --host=0.0.0.0 --port=80 --no-reload