-- Responsables de proyectos, seguimiento y foto de usuario.
-- Requiere Desarrollos.sql. Ejecutar en TicketsDB (se puede ejecutar varias
-- veces sin duplicar nada).
--
-- Reglas:
--  * Cada desarrollo/proyecto tiene tres responsables: líder de proceso,
--    desarrollador y líder de proyecto. Cada uno es un usuario de la tabla
--    Users o un nombre escrito a mano (alguien fuera del panel).
--      - Desarrollador: usuario en Developments.AssignedUserId, o nombre en
--        Developments.DeveloperName (sin usuario).
--      - Líderes: Developments.ProcessLeaderUserId / ProcessLeaderName y
--        Developments.ProjectLeaderUserId / ProjectLeaderName. El nombre se
--        guarda siempre (copia del usuario o texto libre).
--  * DevelopmentFollowUps: seguimiento del proyecto, asociado a un hito
--    (tarea) o en general. Guarda qué se revisó, la conclusión y cómo se va a
--    resolver; queda como historia del desarrollo.
--  * Users.PhotoPath: foto del usuario (writable/uploads/avatars/).

IF COL_LENGTH(N'dbo.Developments', N'DeveloperName') IS NULL
    ALTER TABLE [dbo].[Developments] ADD [DeveloperName] nvarchar(150) COLLATE Modern_Spanish_CI_AS NULL;
GO
IF COL_LENGTH(N'dbo.Developments', N'ProcessLeaderUserId') IS NULL
    ALTER TABLE [dbo].[Developments] ADD [ProcessLeaderUserId] varchar(20) COLLATE Modern_Spanish_CI_AS NULL;
GO
IF COL_LENGTH(N'dbo.Developments', N'ProcessLeaderName') IS NULL
    ALTER TABLE [dbo].[Developments] ADD [ProcessLeaderName] nvarchar(150) COLLATE Modern_Spanish_CI_AS NULL;
GO
IF COL_LENGTH(N'dbo.Developments', N'ProjectLeaderUserId') IS NULL
    ALTER TABLE [dbo].[Developments] ADD [ProjectLeaderUserId] varchar(20) COLLATE Modern_Spanish_CI_AS NULL;
GO
IF COL_LENGTH(N'dbo.Developments', N'ProjectLeaderName') IS NULL
    ALTER TABLE [dbo].[Developments] ADD [ProjectLeaderName] nvarchar(150) COLLATE Modern_Spanish_CI_AS NULL;
GO

-- Seguimiento: historia de revisiones (por hito o general).
IF OBJECT_ID(N'dbo.DevelopmentFollowUps', N'U') IS NULL
BEGIN
    CREATE TABLE [dbo].[DevelopmentFollowUps] (
      [IdFollowUp] int IDENTITY(1, 1) NOT NULL,
      [IdDevelopment] int NOT NULL,
      [IdTask] int NULL,                                                  -- hito (tarea); NULL = seguimiento general
      [Review] nvarchar(2000) COLLATE Modern_Spanish_CI_AS NOT NULL,      -- qué se revisó
      [Conclusion] nvarchar(2000) COLLATE Modern_Spanish_CI_AS NOT NULL,  -- conclusión
      [Resolution] nvarchar(2000) COLLATE Modern_Spanish_CI_AS NOT NULL,  -- cómo se va a resolver
      [CreatedByName] nvarchar(150) COLLATE Modern_Spanish_CI_AS NOT NULL,
      [CreatedAt] datetime2(0) CONSTRAINT [DF_DevelopmentFollowUps_CreatedAt] DEFAULT sysutcdatetime() NOT NULL,
      CONSTRAINT [PK_DevelopmentFollowUps] PRIMARY KEY CLUSTERED ([IdFollowUp]),
      CONSTRAINT [FK_DevelopmentFollowUps_Development] FOREIGN KEY ([IdDevelopment])
        REFERENCES [dbo].[Developments] ([IdDevelopment])
        ON UPDATE NO ACTION
        ON DELETE CASCADE
    );

    CREATE NONCLUSTERED INDEX [IX_DevelopmentFollowUps_Development] ON [dbo].[DevelopmentFollowUps] ([IdDevelopment], [CreatedAt]);
END
GO

-- Foto del usuario.
IF COL_LENGTH(N'dbo.Users', N'PhotoPath') IS NULL
    ALTER TABLE [dbo].[Users] ADD [PhotoPath] nvarchar(255) COLLATE Modern_Spanish_CI_AS NULL;
GO
