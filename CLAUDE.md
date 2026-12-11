# Tradewise API — AI Development Instructions

## 1. Project Overview

Tradewise is a paper-trading platform inspired by the trading experience of Zerodha Kite.

The application provides users with a simulated trading environment where they can explore financial markets, monitor instruments, place buy/sell orders, manage portfolios, and track trading performance without executing real financial transactions.

The platform must support multiple asset classes, including:

- Stocks / Equities
- Cryptocurrencies

The architecture must be configurable and extensible so additional asset classes, exchanges, markets, and market-data providers can be introduced without rewriting the core trading engine.

This is a paper-trading application. Do not implement real-money trading, actual brokerage execution, or real financial transfers unless explicitly requested.

## 2. Technology Stack

### Backend
- PHP 8.4+ (Laravel 13 requirement is 8.3+, 8.4 recommended)
- Laravel 13
- Laravel Sanctum for token-based API authentication (Flutter)

### Database
- MySQL 8.0+

### Frontend
- Flutter

### Development Tools
- Git
- Claude Code
- Laravel Boost

Use the versions and packages actually installed in the repository. Do not assume that an uninstalled package or service is available.

## 3. Documentation Reference

Before implementing any significant feature, consult the relevant project documentation.

| Document | Purpose |
|---|---|
| docs/PROJECT_CONTEXT.md | Product requirements, scope, modules and architecture |
| docs/DATABASE_DESIGN.md | Database conventions, entities and relationships |
| docs/TRADING_ENGINE.md | Trading rules, order execution and financial calculations |
| README.md | Project setup and development instructions |

These documents are the project's business and architectural reference.

If documentation conflicts with the existing implementation, identify the discrepancy before making changes.

Do not silently invent or change business requirements.

## 4. Architectural Principles

Follow a modular monolith architecture with domain-oriented organization.

Keep the application modular, maintainable, testable and suitable for future expansion.

Core principles:

- Controllers must remain thin.
- Business logic must not be implemented directly inside controllers.
- Use dedicated Actions or Services for business operations.
- Use Form Requests for request validation.
- Use API Resources for API response transformation.
- Use Eloquent models for database interaction where appropriate.
- Keep domain logic independent of HTTP request/response handling.
- Use dependency injection.
- Prefer reusable components over duplicated logic.
- Follow SOLID principles where they provide practical value.
- Avoid unnecessary abstraction and overengineering.

Organize code by logical business domains as the application grows.

Do not create unnecessary folders, classes, interfaces or design patterns without a clear purpose.

## 5. Coding Standards

- Follow PSR-12 and Laravel coding conventions.
- Use meaningful class, method and variable names.
- Use strict and appropriate PHP types.
- Prefer explicit return types.
- Avoid excessively long methods.
- Avoid duplicated business logic.
- Avoid magic numbers and hardcoded business rules.
- Use enums or clearly defined constants for fixed internal states.
- Keep configuration outside business logic wherever appropriate.
- Write self-explanatory, maintainable code.
- Add comments for complex business decisions, not obvious code.

Do not introduce new dependencies without evaluating whether Laravel or existing packages already provide the required functionality.

## 6. API Development Standards

- Build versioned REST APIs under /api/v1.
- Use Laravel Sanctum for token-based API authentication (Bearer tokens).
- Do not use cookie-based/CSRF stateful authentication for the Flutter app.
- Use Form Requests for input validation.
- Use API Resources for consistent response formatting.
- Use appropriate HTTP status codes.
- Keep response structures consistent.
- Return meaningful validation and error messages.
- Never expose internal exceptions, SQL queries, stack traces or sensitive information in production API responses.
- Apply authorization and user ownership checks to protected resources.
- Do not trust user-supplied prices, balances, P&L values or execution results.

The API contract must remain compatible with the Flutter application. Do not change existing response structures without considering frontend impact.

## 7. Database Standards

- Use MySQL as the primary database.
- Use migrations for all schema changes.
- Use foreign keys wherever appropriate.
- Add indexes based on actual query patterns.
- Use appropriate unique constraints.
- Use DECIMAL columns for financial values.
- Never use FLOAT or DOUBLE for monetary values or financially significant calculations.
- Never perform financial calculations using PHP floating-point arithmetic. Use `bcmath` (declared as required platform dependency in `composer.json`) or another decimal-safe library.
- Use database transactions for operations involving multiple financial records.
- Use appropriate locking strategies for concurrent financial operations.
- Avoid destructive migrations unless explicitly approved.
- Preserve historical trading records.

Use UTC for internally stored timestamps and handle market-specific time zones explicitly.

## 8. Trading Engine Rules

The trading engine is a critical business component.

Always follow these principles:

- Keep the core trading engine asset-class agnostic.
- Support stocks and cryptocurrencies through configurable market and instrument rules.
- Do not hardcode stock-specific or crypto-specific assumptions into common trading logic.
- Keep market sessions, quantity precision, price precision, minimum order quantities, fees and supported order types configurable.
- Separate market-data retrieval from order execution.
- Never trust prices supplied by the client application.
- Validate instrument trading rules before accepting an order.
- Make order execution atomic.
- Prevent duplicate order execution.
- Maintain an auditable financial transaction history.
- Ensure balances, trades, positions and holdings remain consistent.
- Handle concurrent order placement safely.
- Never assume that successful order creation means successful execution.

Consult docs/TRADING_ENGINE.md before modifying trading-related functionality.

If an execution rule is not documented, ask for clarification instead of inventing one.

## 9. Security Standards

- Protect all private APIs using authentication and authorization.
- Ensure users can access only their own private trading data.
- Validate and sanitize external input.
- Never expose passwords, tokens, API secrets or private configuration.
- Never commit .env files or credentials.
- Use environment variables for secrets and environment-specific settings.
- Follow Laravel security best practices.
- Apply rate limiting to sensitive endpoints.
- Validate ownership before modifying or accessing user-specific records.

## 10. Testing Standards

Write tests for all important business functionality.

Prioritize:

- Authentication and authorization.
- Request validation.
- Order placement.
- Order execution.
- Order cancellation.
- Funds management.
- Trade creation.
- Position calculations.
- Portfolio valuation.
- P&L calculations.
- Duplicate request prevention.
- Concurrent order execution.
- Stock-specific and crypto-specific trading rules.

Use isolated test data and database transactions or appropriate database refresh strategies.

Do not consider a feature complete merely because the API returns HTTP 200.

Verify business correctness through automated tests.

## 11. AI Development Workflow

Before implementing a feature:

1. Read the relevant documentation.
2. Inspect the existing implementation.
3. Understand the existing architecture and dependencies.
4. Identify affected database tables, APIs and business domains.
5. Identify edge cases and potential regressions.
6. Prepare an implementation plan for significant changes.
7. Ask for clarification if requirements are incomplete or contradictory.

During implementation:

- Follow existing project conventions.
- Reuse existing functionality.
- Avoid unnecessary refactoring.
- Do not modify unrelated files.
- Do not create duplicate implementations.
- Do not silently introduce new business rules.

After implementation:

1. Run relevant automated tests.
2. Review the changes for security and data consistency.
3. Verify database migrations.
4. Update relevant documentation when requirements or architectural decisions change.
5. Summarize modified files and outstanding considerations.

## 12. Important Restrictions

- Do not implement real brokerage integrations without explicit approval.
- Do not introduce microservices without an architectural decision.
- Do not hardcode market-specific rules.
- Do not use floating-point arithmetic for financial calculations.
- Do not create database tables or fields based on assumptions alone.
- Do not modify existing Flutter API contracts without considering compatibility.
- Do not install unnecessary packages.
- Do not delete historical trading or financial data.
- Do not claim that tests have passed unless they have actually been executed.

## 13. Decision-Making

When requirements are unclear:

- Explain the ambiguity.
- Present reasonable alternatives.
- Explain the impact of each alternative.
- Ask for a decision before implementing business-critical behaviour.

Prioritize correctness, financial consistency, security, maintainability and simplicity over implementation speed.

**The objective is to build a reliable, extensible and configurable paper-trading platform, not simply a collection of CRUD APIs.**