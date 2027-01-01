# Local development. Needs Docker with Compose v2. The web and mobile apps run outside Docker (README.md).
.PHONY: up down reset migrate test test-db lint logs ps

up: ## start the stack and migrate
	docker compose up -d --build --wait
	docker compose exec -T api php artisan migrate --force
	@echo "API http://localhost:8000 · Mailpit http://localhost:8025"

down:
	docker compose down

reset: ## drop the database volume too
	docker compose down -v

migrate:
	docker compose exec -T api php artisan migrate

test: ## API tests against the stack's Postgres (database malyaty_test); a part of them: make test args=--shard=1/4
	docker compose exec -T -e DB_DATABASE=malyaty_test api composer test -- $(args)

test-db: ## create one more test database, e.g. for a worktree: make test-db name=malyaty_test_wp101_api
	docker compose exec -T postgres createdb -U malyaty -O malyaty $(name)

lint: ## API style and static analysis
	docker compose exec -T api composer lint
	docker compose exec -T api composer analyse

logs:
	docker compose logs -f api horizon

ps:
	docker compose ps
